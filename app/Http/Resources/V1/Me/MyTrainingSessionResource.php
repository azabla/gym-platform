<?php

namespace App\Http\Resources\V1\Me;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the signed-in member's training sessions, for the members app
 * (ADR 0052): when, in the gym's time, how long, where it stands and whether
 * the member may still cancel it in the app, and until when a booked one can be. The trainer's note isn't shown.
 *
 * @mixin TrainingSession
 */
class MyTrainingSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'training_pack_id' => $this->training_pack_id,
            'starts_at' => $this->starts_at->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toIso8601String(),
            'minutes' => $this->minutes,
            'status' => $this->status,
            'asked_for_in_the_app' => $this->requested_by_member,
            'cancel_until' => $this->cancelUntil()->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toIso8601String(),
            'late_cancel_fee' => $this->lateCancelFee(),
            'no_show_fee' => $this->noShowFee(),
            'cancel_fee_now' => $this->feeToCancelAt(CarbonImmutable::now()),
            'can_cancel' => $this->refusalToCancel(true, CarbonImmutable::now()) === null,
        ];
    }
}
