<?php

namespace App\Http\Resources\V1;

use App\Domains\Activity\Models\ActivityRecord;
use App\Reports\MoneyLogText;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A money log record (ADR 0046, 0069): when, where, who, what and its line
 * in the panel's words, with the details as they were stored (amounts as
 * written, dates as Y-m-d) and what it was about.
 *
 * @mixin ActivityRecord
 */
class ActivityRecordResource extends JsonResource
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
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'branch' => $this->branch === null ? null : ['id' => $this->branch->id, 'name' => $this->branch->name],
            'staff' => $this->staff === null ? null : ['id' => $this->staff->id, 'name' => $this->staff->user?->name],
            'action' => $this->action->value,
            'action_label' => __($this->action->label()),
            'line' => MoneyLogText::of($this->resource),
            'flagged' => $this->flagged,
            'subject' => ['type' => $this->subject_type, 'id' => $this->subject_id],
            'details' => (object) $this->detailsWithMember(),
        ];
    }
}
