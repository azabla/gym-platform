<?php

namespace App\Http\Resources\V1;

use App\Domains\Announcements\Models\Announcement;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An announcement that repeats to a saved audience (ADR 0066): what it
 * says, when it repeats, its next run, and its last 10 runs.
 *
 * @mixin RepeatingAnnouncement
 */
class RepeatingAnnouncementResource extends JsonResource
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
            'title' => $this->title,
            'body' => $this->body,
            'audience' => $this->whenLoaded('audience', fn () => $this->audience === null ? null : ['id' => $this->audience->id, 'name' => $this->audience->name]),
            ...RepeatPattern::of($this->resource),
            'stopped' => $this->stopped_at !== null,
            'stopped_at' => $this->stopped_at?->toIso8601String(),
            'runs' => $this->whenLoaded('runs', fn () => $this->runs->map(fn (Announcement $run): array => [
                'id' => $run->id,
                'send_at' => $run->send_at->toIso8601String(),
                'status' => $run->status(),
                'recipients_count' => $run->recipients_count,
            ])->values()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
