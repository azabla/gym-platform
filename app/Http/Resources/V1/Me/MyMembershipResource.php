<?php

namespace App\Http\Resources\V1\Me;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\MembershipFreeze;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Http\Resources\V1\AgreedParts;
use App\Http\Resources\V1\BranchResource;
use App\Http\Resources\V1\MembershipResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the signed-in member's memberships, for the members app. It leaves
 * out what is for staff only: the discount and cancellation reasons, why a
 * freeze was given, and which staff member sold, froze or cancelled it.
 *
 * @mixin Membership
 */
class MyMembershipResource extends JsonResource
{
    /**
     * Load everything the response shows: the plan, branches and freezes, and
     * from Billing the balance and the open payment link, and from Attendance
     * the visits used. One query per
     * relation, however many memberships.
     */
    public static function loadDetails(Membership ...$memberships): void
    {
        (new Collection($memberships))->load(['plan', 'branches', 'freezes', 'changedTo.plan', 'changedFrom.plan']);
        MembershipResource::attachBalances(...$memberships);
        MembershipResource::attachVisitsUsed(...$memberships);
        AgreedParts::attachTo(...$memberships);

        $openPaymentLinks = PaymentLink::query()
            ->pending()
            ->whereIn('membership_id', array_map(fn (Membership $membership): int => $membership->id, $memberships))
            ->get()
            ->keyBy('membership_id');

        foreach ($memberships as $membership) {
            $membership->setRelation('openPaymentLink', $openPaymentLinks->get($membership->id));
        }
    }

    /**
     * Transform the resource into an array, once loadDetails() ran.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'plan' => [
                'id' => $this->plan->id,
                'name' => $this->plan->name,
            ],
            'status' => $this->statusOn(app(CurrentOrganization::class)->get()->today()),
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'price' => $this->price,
            'amount_paid' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->amountPaid),
            'balance_due' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->balanceDue),
            // What to pay now and the parts agreed, none when none are (ADR 0077).
            'due_now' => $this->when($this->relationLoaded('agreementStanding'), fn (): ?Money => AgreedParts::dueNowOn($this->resource)),
            'parts' => $this->when($this->relationLoaded('agreementStanding'), fn (): array => AgreedParts::of($this->resource)),
            'valid_at_all_branches' => $this->valid_at_all_branches,
            'branches' => BranchResource::collection($this->whenLoaded('branches')),
            // Visits free: used ones and those held by booked classes taken away (ADR 0063).
            'visits_remaining' => $this->visit_limit === null ? null : $this->whenLoaded(
                'visitsUsed',
                fn (int $visitsUsed) => max(0, $this->visit_limit - $visitsUsed - ($this->relationLoaded('visitsHeld') ? (int) $this->getRelation('visitsHeld') : 0)),
            ),
            'visits_held' => $this->visit_limit === null ? null : $this->whenLoaded('visitsHeld'),
            'freeze_days_allowed' => $this->freeze_days_allowed,
            'freeze_days_used' => $this->whenLoaded('freezes', fn () => $this->freezeDaysUsed()),
            'freeze_days_left' => $this->whenLoaded('freezes', fn () => max(0, $this->freeze_days_allowed - $this->freezeDaysUsed())),
            'freezes' => $this->whenLoaded('freezes', fn () => $this->freezes->map(fn (MembershipFreeze $freeze): array => [
                'id' => $freeze->id,
                'starts_on' => $freeze->starts_on->toDateString(),
                'ends_on' => $freeze->ends_on->toDateString(),
                'days' => $freeze->days(),
                'frozen_in_app' => $freeze->isFromTheApp(),
            ])->all()),
            'sold_in_app' => $this->sold_in_app,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            // A change of plan (ADR 0078): the membership on the other side of it, what the part not
            // used was worth, and what of the money paid is still to give back.
            'changed_to' => $this->whenLoaded('changedTo', fn (Membership $changedTo): array => MembershipResource::changed($changedTo)),
            'changed_from' => $this->whenLoaded('changedFrom', fn (Membership $changedFrom): array => MembershipResource::changed($changedFrom)),
            'unused_value' => $this->changed_to_id === null ? null : $this->unusedValue(),
            'left_to_refund' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->leftToRefund),
            'open_payment_link' => $this->whenLoaded(
                'openPaymentLink',
                fn (PaymentLink $paymentLink) => new MyPaymentLinkResource($paymentLink),
            ),
        ];
    }
}
