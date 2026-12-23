<?php

namespace App\Http\Resources\V1;

use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\LeadNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Someone who asked about joining, for the staff app (ADR 0075): who they
 * are, where they came from and stand, who follows them up and when, and,
 * for one lead, their history, newest first.
 *
 * @mixin Lead
 */
class LeadResource extends JsonResource
{
    /** What every response shows, loaded once however many leads. */
    public const DETAILS = ['branch', 'assignedTo.user', 'addedBy.user', 'referredBy'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'phone' => $this->phone,
            'email' => $this->email,
            'source' => $this->source,
            'interest' => $this->interest,
            'status' => $this->status,
            'branch' => $this->branch === null ? null : ['id' => $this->branch->id, 'name' => $this->branch->name],
            'assigned_to' => $this->assignedTo === null ? null : ['id' => $this->assignedTo->id, 'name' => (string) $this->assignedTo->user?->name],
            'next_follow_up_on' => $this->next_follow_up_on?->toDateString(),
            'member_id' => $this->member_id,
            'referred_by' => $this->referredBy === null ? null : ['id' => $this->referredBy->id, 'name' => $this->referredBy->full_name],
            'added_at' => $this->created_at?->toIso8601String(),
            'added_by' => $this->addedBy === null ? null : ['id' => $this->addedBy->id, 'name' => (string) $this->addedBy->user?->name],
            'trial_started_at' => $this->trial_started_at?->toIso8601String(),
            'joined_at' => $this->joined_at?->toIso8601String(),
            'lost' => $this->lost_at === null ? null : ['at' => $this->lost_at->toIso8601String(), 'reason' => (string) $this->lost_reason],
            'history' => $this->whenLoaded('notes', fn (): array => $this->notes->map(fn (LeadNote $note): array => [
                'id' => $note->id,
                'kind' => $note->kind,
                'body' => $note->body,
                'by' => $note->staff === null ? null : ['id' => $note->staff->id, 'name' => (string) $note->staff->user?->name],
                'at' => $note->created_at->toIso8601String(),
            ])->values()->all()),
        ];
    }
}
