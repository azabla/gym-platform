<?php

namespace App\Http\Resources\V1;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An offer scheduled for later (ADR 0064): its terms, when it goes and
 * where it stands. Once given, how many members got a code and how many
 * were skipped; with its members loaded, who was chosen.
 *
 * @mixin ScheduledOffer
 */
class ScheduledOfferResource extends JsonResource
{
    /**
     * The relations a scheduled offer response shows.
     */
    public const RELATIONS = ['scheduledBy.user', 'audience'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status(),
            'offer' => $this->offer,
            'discount' => $this->discount,
            'ends_on' => $this->ends_on->toDateString(),
            'covers_plans' => $this->covers_plans,
            'covers_training' => $this->covers_training,
            'covers_class_passes' => $this->covers_class_passes,
            'note' => $this->note,
            'send_at' => $this->send_at->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'members_count' => $this->members_count ?? $this->members()->count(),
            'given_count' => $this->given_count,
            'skipped_count' => $this->skipped_count,
            'audience' => $this->whenLoaded('audience', fn () => $this->audience === null ? null : ['id' => $this->audience->id, 'name' => $this->audience->name]),
            'not_given_at' => $this->not_given_at?->toIso8601String(),
            'not_given_count' => $this->not_given_count,
            'repeating_offer_id' => $this->repeating_offer_id,
            'members' => $this->whenLoaded('members', fn () => $this->members->map(fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->full_name,
            ])->values()),
            'scheduled_by' => $this->whenLoaded('scheduledBy', fn (Staff $staff) => [
                'id' => $staff->id,
                'name' => $staff->user?->name,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
