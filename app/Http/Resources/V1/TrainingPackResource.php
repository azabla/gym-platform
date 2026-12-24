<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member's training pack, for the staff app (ADR 0052): the member,
 * package, trainer and branch, its days and sessions, and from Billing what
 * is paid and owed. Trainers get no money.
 *
 * @mixin TrainingPack
 */
class TrainingPackResource extends JsonResource
{
    /**
     * Load everything the response shows, one query a relation however many
     * packs. Lists count the sessions in their query (withSessionCounts()).
     */
    public static function loadDetails(TrainingPack ...$packs): void
    {
        (new Collection($packs))->load(['member', 'package', 'trainer.user', 'branch']);

        $balances = Payment::balancesOfTraining($packs);

        foreach ($packs as $pack) {
            $pack->setRelation('balance', $balances[$pack->id]);
        }

        AgreedParts::attachTo(...$packs);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $seesMoney = app(CurrentStaff::class)->get()->role !== StaffRole::Trainer;

        return [
            'id' => $this->id,
            'member' => ['id' => $this->member_id, 'full_name' => (string) $this->member?->full_name, 'phone' => (string) $this->member?->phone],
            'package' => ['id' => $this->training_package_id, 'name' => (string) $this->package?->name],
            'trainer' => ['id' => $this->trainer_staff_id, 'name' => (string) $this->trainer?->user?->name],
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'status' => $this->statusOn(app(CurrentOrganization::class)->get()->today()),
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'sessions' => [
                'count' => $this->sessions_count,
                'used' => $this->sessionsUsed(),
                'booked' => $this->sessionsHeld(),
                'left_to_book' => $this->sessionsLeftToBook(),
            ],
            'price' => $seesMoney ? $this->price : null,
            'list_price' => $seesMoney ? $this->list_price : null,
            'discount_reason' => $seesMoney ? $this->discount_reason : null,
            'amount_paid' => $seesMoney ? $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->amountPaid) : null,
            'balance_due' => $seesMoney ? $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->balanceDue) : null,
            // What the member agreed to pay in parts (ADR 0077).
            'due_now' => $seesMoney ? $this->when($this->relationLoaded('agreementStanding'), fn (): ?Money => AgreedParts::dueNowOn($this->resource)) : null,
            'parts' => $seesMoney ? $this->when($this->relationLoaded('agreementStanding'), fn (): array => AgreedParts::of($this->resource)) : null,
            'agreement' => $seesMoney ? $this->when($this->relationLoaded('agreementStanding'), fn (): ?array => AgreedParts::agreementOn($this->resource)) : null,
            'cancelled' => $this->cancelled_at === null ? null : ['at' => $this->cancelled_at->toIso8601String(), 'reason' => $this->cancel_reason],
        ];
    }
}
