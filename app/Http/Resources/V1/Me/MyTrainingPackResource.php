<?php

namespace App\Http\Resources\V1\Me;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Http\Resources\V1\AgreedParts;
use App\Http\Resources\V1\BranchResource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the signed-in member's training packs, for the members app (ADR
 * 0052): the package, the trainer, the sessions used, booked and left, the
 * days it runs, and from Billing what is paid and owed. With its sessions
 * on the pack's own page.
 *
 * @mixin TrainingPack
 */
class MyTrainingPackResource extends JsonResource
{
    /**
     * Load everything the response shows: the package, trainer and branch,
     * and the balances, one query each however many packs.
     */
    public static function loadDetails(TrainingPack ...$packs): void
    {
        (new Collection($packs))->load(['package', 'trainer.user', 'branch'])->loadCount([
            'sessions as sessions_used' => fn ($sessions) => $sessions->whereIn('status', TrainingSessionStatus::using()),
            'sessions as sessions_held' => fn ($sessions) => $sessions->whereIn('status', TrainingSessionStatus::holding()),
        ]);

        $balances = Payment::balancesOfTraining($packs);

        foreach ($packs as $pack) {
            $pack->setRelation('balance', $balances[$pack->id]);
        }

        AgreedParts::attachTo(...$packs);
    }

    /**
     * A fee a session asked for now would keep (ADR 0087), or null for none.
     */
    private function feeInForce(GymRule $rule): ?Money
    {
        $fee = GymRules::at($this->branch_id, $this->organization_id)->fee($rule);

        return $fee->isPositive() ? $fee : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'package' => [
                'id' => $this->training_package_id,
                'name' => (string) $this->package?->name,
            ],
            'trainer' => [
                'id' => $this->trainer_staff_id,
                'name' => (string) $this->trainer?->user?->name,
            ],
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
            'session_lengths' => TrainingSession::LENGTHS,
            'late_cancel_fee' => $this->feeInForce(GymRule::SessionLateCancelFee),
            'no_show_fee' => $this->feeInForce(GymRule::SessionNoShowFee),
            'price' => $this->price,
            'amount_paid' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->amountPaid),
            'balance_due' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->balanceDue),
            // What to pay now and the parts agreed, none when none are (ADR 0077).
            'due_now' => $this->when($this->relationLoaded('agreementStanding'), fn (): ?Money => AgreedParts::dueNowOn($this->resource)),
            'parts' => $this->when($this->relationLoaded('agreementStanding'), fn (): array => AgreedParts::of($this->resource)),
            'session_list' => MyTrainingSessionResource::collection($this->whenLoaded('sessions')),
        ];
    }
}
