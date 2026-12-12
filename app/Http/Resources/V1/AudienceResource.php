<?php

namespace App\Http\Resources\V1;

use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A saved audience (ADR 0065): its name, its rules, and how many members
 * it holds now for the staff member asking. A single audience also lists
 * its first members.
 *
 * @mixin Audience
 */
class AudienceResource extends JsonResource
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
            'name' => $this->name,
            'rules' => (object) $this->audienceRules()->toArray(),
            'members_count' => $this->getAttribute('members_count'),
            'members' => $this->when($this->resource->relationLoaded('firstMembers'), fn () => $this->resource->getRelation('firstMembers')->map(fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->full_name,
            ])->values()),
            'archived' => $this->trashed(),
            'saved_by' => $this->whenLoaded('createdBy', fn (Staff $staff) => ['id' => $staff->id, 'name' => $staff->user?->name]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
