<?php

namespace App\Http\Resources\V1;

use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStanding;

/**
 * A shift with where it stands (ADR 0079), as the rota and a staff member's
 * own shifts give it. Moments are in the gym's time zone.
 */
final class ShiftDetails
{
    /**
     * @return array{id: int, day: string, starts_at: string, ends_at: string, minutes: int, branch: array{id: int, name: string}, state: string, came_at: string|null, went_at: string|null, minutes_late: int, minutes_early: int, changed: bool, swapped_with: string|null, note: string|null}
     */
    public static function of(Shift $shift, ShiftStanding $standing, string $timezone): array
    {
        return [
            'id' => $shift->id,
            'day' => $shift->day->toDateString(),
            'starts_at' => $shift->starts_at->setTimezone($timezone)->toIso8601String(),
            'ends_at' => $shift->ends_at->setTimezone($timezone)->toIso8601String(),
            'minutes' => $shift->minutes(),
            'branch' => ['id' => $shift->branch_id, 'name' => (string) $shift->branch?->name],
            'state' => $standing->state->value,
            'came_at' => $standing->cameAt?->setTimezone($timezone)->toIso8601String(),
            'went_at' => $standing->wentAt?->setTimezone($timezone)->toIso8601String(),
            'minutes_late' => $standing->minutesLate,
            'minutes_early' => $standing->minutesEarly,
            'changed' => $shift->changed_at !== null,
            'swapped_with' => $shift->swappedWith?->user?->name,
            'note' => $shift->note,
        ];
    }
}
