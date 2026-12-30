<?php

namespace App\Http\Resources\V1;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A training session, for the staff app (ADR 0052): when in the gym's time,
 * with whom, where it stands, and what it earned the trainer, shown to the
 * roles that see money and to the trainer themselves.
 *
 * @mixin TrainingSession
 */
class TrainingSessionResource extends JsonResource
{
    /** The relations the response shows. */
    public const RELATIONS = ['member', 'trainer.user', 'pack.package'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $staff = app(CurrentStaff::class)->get();
        $now = CarbonImmutable::now();

        return [
            'id' => $this->id,
            'training_pack_id' => $this->training_pack_id,
            'package' => $this->whenLoaded('pack', fn () => ['id' => $this->pack->training_package_id, 'name' => (string) $this->pack->package?->name]),
            'member' => $this->whenLoaded('member', fn () => ['id' => $this->member_id, 'full_name' => (string) $this->member?->full_name, 'phone' => (string) $this->member?->phone]),
            'trainer' => $this->whenLoaded('trainer', fn () => ['id' => $this->trainer_staff_id, 'name' => (string) $this->trainer?->user?->name]),
            'starts_at' => $this->starts_at->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toIso8601String(),
            'minutes' => $this->minutes,
            'status' => $this->status,
            'asked_for_in_the_app' => $this->requested_by_member,
            'note' => $this->note,
            'can_mark' => $this->refusalToMark($now) === null,
            'cancel_fee_now' => $this->feeToCancelAt($now),
            'can_answer' => $this->refusalToAnswer($now) === null,
            'earned' => $staff->role->seesMoney() || $staff->id === $this->trainer_staff_id ? $this->earned() : null,
        ];
    }
}
