<?php

declare(strict_types=1);

namespace App\Domains\Billing\Changes;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Events\PlanChanged;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Changes\PlacesAfterAPlanChange;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Memberships\Pricing\UnusedPart;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Changing a member's plan partway through, with credit for what they paid
 * and didn't use (ADR 0078): what it comes to before it is made, and making
 * it. The credit is what they paid less what they used. As much of it as the
 * new plan costs moves to the new membership, never as money taken; the rest
 * is left to refund on the old one. Someone who paid less than they used
 * still owes the difference on the old one.
 */
final readonly class PlanChange
{
    private function __construct(
        public Membership $membership,
        public Plan $plan,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public UnusedPart $unused,
        public Money $price,
        public Money $credit,
        public Money $moved,
        public Money $toPay,
        public Money $leftToRefund,
        public Money $stillOwed,
        public PlacesAfterAPlanChange $places,
    ) {}

    /**
     * What changing the membership to the plan today comes to, at the price
     * Pricing chose or a discount staff typed.
     */
    public static function quote(Membership $membership, Plan $plan, PriceChoice|Discount $price, CarbonImmutable $today): self
    {
        $startsOn = $membership->changesOn($today);
        $unused = UnusedPart::of($membership, $today);
        $newPrice = $price instanceof Discount ? $price->appliedTo($plan->price) : $price->price;

        $nothing = Money::zero($membership->price->currency);
        $paidLessUsed = Payment::balanceOf($membership)->amountPaid->subtract($membership->price->subtract($unused->value));
        $credit = $paidLessUsed->isPositive() ? $paidLessUsed : $nothing;
        $moved = $credit->isGreaterThan($newPrice) ? $newPrice : $credit;

        return new self(
            $membership,
            $plan,
            $startsOn,
            $plan->endsOnFor($startsOn),
            $unused,
            $newPrice,
            $credit,
            $moved,
            $newPrice->subtract($moved),
            $credit->subtract($moved),
            $paidLessUsed->isNegative() ? $paidLessUsed->negate() : $nothing,
            PlacesAfterAPlanChange::of($membership, $plan, $today, CarbonImmutable::now()),
        );
    }

    /**
     * Change the membership to the plan today, and move the credit to it. An
     * open payment link and a running part agreement on the old one end with
     * it, and so do places in classes the new plan doesn't include. Returns
     * the new membership.
     *
     * @throws MembershipRefused|PaymentRefused
     */
    public static function make(Membership $membership, Plan $plan, PriceChoice|Discount $price, Staff $by, CarbonImmutable $today): Membership
    {
        $new = DB::transaction(function () use ($membership, $plan, $price, $by, $today): Membership {
            // Locked as payments lock it, so none lands between the sums and the change.
            $old = Membership::query()->whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $refusal = $old->refusalToChangeTo($plan, $today);

            if ($refusal !== null) {
                throw $refusal;
            }

            $quote = self::quote($old, $plan, $price, $today);

            if (! $quote->mayBeMadeBy($by)) {
                throw PaymentRefused::creditNeedsAManager($quote->leftToRefund);
            }

            PaymentLink::query()->whereBelongsTo($old)->pending()->get()->each(fn (PaymentLink $link) => $link->cancel($by));
            PaymentAgreement::runningFor($old)?->end($by, __('Changed to :plan.', ['plan' => $plan->name]));

            $new = $old->changeTo($plan, $price, $by, $today);
            $branch = $new->member()->firstOrFail()->homeBranch()->firstOrFail();

            $quote->places->settle($by, CarbonImmutable::now());

            if ($quote->moved->isPositive()) {
                Payment::moveToTheNewPlan($old, $new, $quote->moved, $branch, $today, $by);
            }

            Activity::record(ActivityAction::MembershipChanged, $old, $by, $branch->id, [
                'from' => $old->plan()->firstOrFail()->name,
                'to' => $plan->name,
                'ends_on' => $new->ends_on,
                'price' => $new->price,
                'unused' => $quote->unused->value,
                'credit' => $quote->moved,
                'to_pay' => $quote->toPay,
                'left_to_refund' => $quote->leftToRefund->isPositive() ? $quote->leftToRefund : null,
                'still_owed' => $quote->stillOwed->isPositive() ? $quote->stillOwed : null,
            ], flagged: $quote->leftToRefund->isPositive() || $new->price->isLessThan($old->price));

            PlanChanged::dispatch($old, $new, $quote->moved, count($quote->places->lost));

            return $new;
        });

        $membership->refresh();

        return $new;
    }

    /**
     * How many of the member's memberships are queued after it, which move to
     * follow the new plan.
     */
    public function queuedAfterIt(): int
    {
        return Membership::query()
            ->where('member_id', $this->membership->member_id)
            ->notCancelled()
            ->where('starts_on', '>', $this->membership->ends_on->toDateString())
            ->count();
    }

    /**
     * Whether the staff member may make it: leaving money to give back is for
     * owners and managers, as cancelling a membership is (ADR 0006).
     */
    public function mayBeMadeBy(Staff $staff): bool
    {
        return ! $this->leftToRefund->isPositive() || in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true);
    }
}
