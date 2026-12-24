<?php

namespace App\Http\Resources\V1;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Members\Photos\MemberPhoto;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * A check-in, as the desk sees it: the decision and why, who came, with which
 * membership, and what they still owe on it, so the desk can ask.
 *
 * @mixin CheckIn
 */
class CheckInResource extends JsonResource
{
    private const RELATIONS = ['branch', 'member', 'membership.plan', 'checkedInBy.user'];

    /**
     * Load everything a check-in response shows: the relations above and the
     * balance of the membership, from Billing.
     */
    public static function loadDetails(CheckIn ...$checkIns): void
    {
        (new Collection($checkIns))->load(self::RELATIONS);

        MembershipResource::attachBalances(...array_values(array_filter(
            array_map(fn (CheckIn $checkIn): ?Membership => $checkIn->membership, $checkIns),
        )));
    }

    /**
     * Give the check-in just made what the member is late with today (ADR
     * 0077), so the desk can talk to them: they are let in all the same.
     * Trainers aren't told, as they see no money.
     */
    public static function attachLateParts(CheckIn $checkIn): void
    {
        if (Gate::denies('viewAny', PaymentAgreement::class)) {
            $checkIn->setRelation('late', null);

            return;
        }

        $memberId = $checkIn->member_id;
        $late = $memberId === null ? [] : (PaymentAgreement::lateOfMembers([$memberId], app(CurrentOrganization::class)->get()->today())[$memberId] ?? []);

        $checkIn->setRelation('late', array_map(fn (array $one): array => [
            'agreement_id' => $one['agreement']->id,
            'for' => $one['agreement']->saleName(),
            'membership_id' => $one['agreement']->membership_id,
            'training_pack_id' => $one['agreement']->training_pack_id,
            'class_pass_id' => $one['agreement']->class_pass_id,
            'amount' => $one['standing']->late,
            'due_on' => $one['standing']->nextPart()?->part->due_on->toDateString(),
        ], $late));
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
            'decision' => $this->result === CheckInResult::Allowed ? 'allow' : 'deny',
            'reason_code' => $this->reason_code,
            'method' => $this->method,
            'checked_in_at' => $this->checked_in_at->toIso8601String(),
            'offline' => $this->offline,
            'server_disagrees' => $this->server_disagrees,
            'server_reason_code' => $this->server_reason_code,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'member' => $this->whenLoaded('member', fn (Member $member) => [
                'id' => $member->id,
                'full_name' => $member->full_name,
                'phone' => $member->phone,
                'photo_url' => app(MemberPhoto::class)->urlFor($member),
            ]),
            'membership' => $this->whenLoaded('membership', fn (Membership $membership) => [
                'id' => $membership->id,
                'plan' => [
                    'id' => $membership->plan->id,
                    'name' => $membership->plan->name,
                ],
                'starts_on' => $membership->starts_on->toDateString(),
                'ends_on' => $membership->ends_on->toDateString(),
                'balance_due' => $this->balanceDue($membership),
            ]),
            'late' => $this->when($this->relationLoaded('late'), fn (): ?array => $this->getRelation('late')),
            'checked_in_by' => $this->whenLoaded('checkedInBy', fn (Staff $staff) => [
                'id' => $staff->id,
                'name' => $staff->user->name,
            ]),
        ];
    }

    /**
     * What is still owed on the membership, once loadDetails() attached it.
     */
    private function balanceDue(Membership $membership): ?Money
    {
        $balance = $membership->relationLoaded('balance') ? $membership->getRelation('balance') : null;

        return $balance instanceof MembershipBalance ? $balance->balanceDue : null;
    }
}
