<?php

namespace App\Http\Resources\V1;

use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An offer that repeats to a saved audience (ADR 0066): its terms, when it
 * repeats, its next run, and its last 10 runs (scheduled offers).
 *
 * @mixin RepeatingOffer
 */
class RepeatingOfferResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'offer' => $this->offer,
            'discount' => $this->discount,
            'valid_days' => $this->valid_days,
            'covers_plans' => $this->covers_plans,
            'covers_training' => $this->covers_training,
            'covers_class_passes' => $this->covers_class_passes,
            'note' => $this->note,
            'audience' => $this->whenLoaded('audience', fn () => $this->audience === null ? null : ['id' => $this->audience->id, 'name' => $this->audience->name]),
            ...RepeatPattern::of($this->resource),
            'stopped' => $this->stopped_at !== null,
            'stopped_at' => $this->stopped_at?->toIso8601String(),
            'runs' => $this->whenLoaded('runs', fn () => $this->runs->map(fn (ScheduledOffer $run): array => [
                'id' => $run->id,
                'send_at' => $run->send_at->toIso8601String(),
                'status' => $run->status(),
                'given_count' => $run->given_count,
                'skipped_count' => $run->skipped_count,
            ])->values()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
