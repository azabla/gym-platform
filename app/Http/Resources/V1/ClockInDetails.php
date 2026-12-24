<?php

namespace App\Http\Resources\V1;

use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInChange;
use App\Domains\Shifts\Models\Shift;

/**
 * When someone came and went, the shift it was for, null for extra time, and
 * what was changed by hand (ADR 0079). Moments are in the gym's time zone.
 */
final class ClockInDetails
{
    /** What to load with a clock-in before giving it. */
    public const RELATIONS = ['staff.user', 'branch', 'recordedBy.user', 'changes.changedBy.user'];

    /**
     * @return array<string, mixed>
     */
    public static function of(ClockIn $clockIn, ?Shift $shift, string $timezone): array
    {
        return [
            'id' => $clockIn->id,
            'staff' => ['id' => $clockIn->staff_id, 'name' => (string) $clockIn->staff?->user?->name],
            'branch' => ['id' => $clockIn->branch_id, 'name' => (string) $clockIn->branch?->name],
            'clocked_in_at' => $clockIn->clocked_in_at->setTimezone($timezone)->toIso8601String(),
            'clocked_out_at' => $clockIn->clocked_out_at?->setTimezone($timezone)->toIso8601String(),
            'minutes' => $clockIn->clocked_out_at === null ? null : $clockIn->minutes(),
            'shift' => $shift === null ? null : [
                'id' => $shift->id,
                'starts_at' => $shift->starts_at->setTimezone($timezone)->toIso8601String(),
                'ends_at' => $shift->ends_at->setTimezone($timezone)->toIso8601String(),
            ],
            'to_check' => $clockIn->removed_at === null && $clockIn->isToCheck(),
            'recorded_by' => $clockIn->recordedBy === null ? null : ['id' => $clockIn->recordedBy->id, 'name' => (string) $clockIn->recordedBy->user?->name],
            'removed' => $clockIn->removed_at !== null,
            'changes' => $clockIn->changes->sortBy('id')->values()->map(fn (ClockInChange $change): array => [
                'by' => (string) $change->changedBy?->user?->name,
                'at' => $change->created_at?->setTimezone($timezone)->toIso8601String(),
                'reason' => $change->reason,
                'was_in_at' => $change->was_in_at?->setTimezone($timezone)->toIso8601String(),
                'was_out_at' => $change->was_out_at?->setTimezone($timezone)->toIso8601String(),
                'in_at' => $change->in_at?->setTimezone($timezone)->toIso8601String(),
                'out_at' => $change->out_at?->setTimezone($timezone)->toIso8601String(),
            ])->all(),
        ];
    }
}
