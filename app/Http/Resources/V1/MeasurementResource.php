<?php

namespace App\Http\Resources\V1;

use App\Domains\Training\Models\Measurement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One day's body measurements of a member (ADR 0074), for both apps: the
 * values measured keyed by measure (weight in kg, lengths in cm, body fat
 * and muscle mass in %, resting heart rate in bpm), the BMI where a weight
 * and a height are known, the note, and who recorded it (null when the
 * member did, in the app).
 *
 * @mixin Measurement
 */
class MeasurementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'member_id' => $this->member_id,
            'taken_on' => $this->taken_on->toDateString(),
            'values' => (object) $this->values(),
            'bmi' => $this->bmi(),
            'note' => $this->note,
            'recorded_by' => $this->recorded_by_staff_id === null ? null : ['id' => $this->recorded_by_staff_id, 'name' => (string) $this->recordedBy?->user?->name],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
