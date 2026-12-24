<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin Membership
 */
class MembershipResource extends JsonResource
{
    /**
     * The relations a full membership response shows. Without them, the
     * response leaves out who sold or cancelled it, its branches and the
     * memberships it was changed to or from.
     */
    private const RELATIONS = ['plan', 'branches', 'freezes.frozenBy.user', 'soldBy.user', 'cancelledBy.user', 'changedTo.plan', 'changedFrom.plan'];

    /**
     * Load everything a full membership response shows: the relations above
     * and the balance. One query per relation, however many memberships.
     */
    public static function loadDetails(Membership ...$memberships): void
    {
        (new Collection($memberships))->load(self::RELATIONS);
        self::attachBalances(...$memberships);
        self::attachVisitsUsed(...$memberships);
        self::attachOpenPaymentLinks(...$memberships);
        AgreedParts::attachTo(...$memberships);
    }

    /**
     * Give each membership its open payment link, if any, from Billing, in one
     * query for all of them (ADR 0031). A link at a branch the staff member
     * doesn't work at isn't shown, as in the lists (ADR 0025).
     */
    public static function attachOpenPaymentLinks(Membership ...$memberships): void
    {
        $openPaymentLinks = PaymentLink::query()
            ->pending()
            ->forAnyOf(app(CurrentStaff::class)->get()->limitedToBranchIds())
            ->whereIn('membership_id', array_map(fn (Membership $membership): int => $membership->id, $memberships))
            ->get()
            ->keyBy('membership_id');

        foreach ($memberships as $membership) {
            $membership->setRelation('openPaymentLink', $openPaymentLinks->get($membership->id));
        }
    }

    /**
     * Give each membership the visits used on it and those held by booked
     * classes (ADR 0016, 0063), by check-ins and classes, for all of them at
     * once.
     */
    public static function attachVisitsUsed(Membership ...$memberships): void
    {
        $timezone = app(CurrentOrganization::class)->get()->timezone;
        $visitsUsed = app(Visits::class)->usedOn($timezone, ...$memberships);
        $visitsHeld = app(Visits::class)->heldOn($timezone, ...$memberships);

        foreach ($memberships as $membership) {
            $membership->setRelation('visitsUsed', $visitsUsed[$membership->id]);
            $membership->setRelation('visitsHeld', $visitsHeld[$membership->id]);
        }
    }

    /**
     * Give each membership its balance from Billing (what has been paid and
     * what is still due), in one query for all of them. It is looked up here,
     * in the HTTP layer, because the Memberships domain doesn't depend on Billing.
     */
    public static function attachBalances(Membership ...$memberships): void
    {
        $balances = Payment::balancesOf($memberships);

        foreach ($memberships as $membership) {
            $membership->setRelation('balance', $balances[$membership->id]);
        }
    }

    /**
     * Transform the resource into an array. The status is for today where the
     * gym is; the amount paid and balance due appear once attachBalances() ran.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $seesParts = Gate::allows('viewAny', PaymentAgreement::class);

        return [
            'id' => $this->id,
            'member_id' => $this->member_id,
            'plan' => [
                'id' => $this->plan->id,
                'name' => $this->plan->name,
            ],
            'status' => $this->statusOn(app(CurrentOrganization::class)->get()->today()),
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'list_price' => $this->list_price,
            'price' => $this->price,
            'discount' => $this->discount_reason === null ? null : [
                'amount' => $this->list_price->subtract($this->price),
                'reason' => $this->discount_reason,
            ],
            'amount_paid' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->amountPaid),
            'balance_due' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->balanceDue),
            // What the member agreed to pay in parts; trainers aren't shown it (ADR 0077).
            'due_now' => $seesParts ? $this->when($this->relationLoaded('agreementStanding'), fn (): ?Money => AgreedParts::dueNowOn($this->resource)) : null,
            'parts' => $seesParts ? $this->when($this->relationLoaded('agreementStanding'), fn (): array => AgreedParts::of($this->resource)) : null,
            'agreement' => $seesParts ? $this->when($this->relationLoaded('agreementStanding'), fn (): ?array => AgreedParts::agreementOn($this->resource)) : null,
            'valid_at_all_branches' => $this->valid_at_all_branches,
            'branches' => BranchResource::collection($this->whenLoaded('branches')),
            'visit_limit' => $this->visit_limit,
            'visits_used' => $this->whenLoaded('visitsUsed'),
            'visits_held' => $this->whenLoaded('visitsHeld'),
            'freeze_days_allowed' => $this->freeze_days_allowed,
            'freeze_days_used' => $this->whenLoaded('freezes', fn () => $this->freezeDaysUsed()),
            'freezes' => MembershipFreezeResource::collection($this->whenLoaded('freezes')),
            'sold_by' => $this->whenLoaded('soldBy', fn (Staff $staff) => $this->staffMember($staff)),
            'sold_in_app' => $this->sold_in_app,
            'sold_at' => $this->created_at?->toIso8601String(),
            'cancellation' => $this->cancelled_at === null ? null : [
                'cancelled_at' => $this->cancelled_at->toIso8601String(),
                'cancelled_by' => $this->whenLoaded('cancelledBy', fn (Staff $staff) => $this->staffMember($staff)),
                'reason' => $this->cancellation_reason,
            ],
            // A change of plan (ADR 0078): the membership on the other side of it, what the part not
            // used was worth, and what of the money paid is still to give back.
            'changed_to' => $this->whenLoaded('changedTo', fn (Membership $changedTo): array => self::changed($changedTo)),
            'changed_from' => $this->whenLoaded('changedFrom', fn (Membership $changedFrom): array => self::changed($changedFrom)),
            'unused_value' => $this->changed_to_id === null ? null : $this->unusedValue(),
            'left_to_refund' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->leftToRefund),
            'open_payment_link' => $this->whenLoaded('openPaymentLink', fn (PaymentLink $paymentLink) => [
                'id' => $paymentLink->id,
                'amount' => $paymentLink->amount,
                'checkout_url' => $paymentLink->checkout_url,
                'created_at' => $paymentLink->created_at?->toIso8601String(),
            ]),
        ];
    }

    /**
     * The membership on the other side of a change of plan, in short.
     *
     * @return array{id: int, plan: array{id: int, name: string}, starts_on: string, ends_on: string}
     */
    public static function changed(Membership $membership): array
    {
        return [
            'id' => $membership->id,
            'plan' => ['id' => $membership->plan_id, 'name' => (string) $membership->plan?->name],
            'starts_on' => $membership->starts_on->toDateString(),
            'ends_on' => $membership->ends_on->toDateString(),
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    private function staffMember(Staff $staff): array
    {
        return [
            'id' => $staff->id,
            'name' => $staff->user->name,
        ];
    }
}
