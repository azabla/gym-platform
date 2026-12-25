<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shifts\Events\WeekSet;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One window of a staff member's working week (ADR 0079): a weekday (1 is
 * Monday, 7 is Sunday) at a branch, from and until a time, as "HH:MM:SS" in
 * the gym's time zone; ending earlier than starting means the next morning.
 * Their shifts are made from it (Rota). Trainers have Trainer hours instead.
 *
 * @property int $weekday
 * @property string $starts_at
 * @property string $ends_at
 */
class StaffHour extends Model
{
    use BelongsToOrganization;

    private const MINUTES_A_DAY = 1440;

    /**
     * Replace the staff member's whole week, and make their shifts still to
     * come from it, except on days changed by hand. An empty week means no
     * shifts.
     *
     * @param  list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>  $week
     *
     * @throws ShiftRefused
     */
    public static function setFor(Staff $staff, array $week, Staff $by, CarbonImmutable $now): void
    {
        $refusal = static::refusalToSet($staff, $week);

        if ($refusal !== null) {
            throw $refusal;
        }

        DB::transaction(function () use ($staff, $week, $by, $now): void {
            Rota::lock($staff);
            $before = static::weekOf($staff);
            static::query()->where('staff_id', $staff->id)->delete();

            foreach ($week as $window) {
                $hour = new self;
                $hour->forceFill([
                    'organization_id' => $staff->organization_id,
                    'staff_id' => $staff->id,
                    'branch_id' => $window['branch_id'],
                    'weekday' => $window['weekday'],
                    'starts_at' => self::time($window['starts_at']),
                    'ends_at' => self::time($window['ends_at']),
                ])->save();
            }

            Rota::make($staff, $now);

            if (static::weekOf($staff) !== $before) {
                WeekSet::dispatch($staff, $by);
            }
        });
    }

    /**
     * The hours set for the staff member, through the week.
     *
     * @return list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>
     */
    public static function weekOf(Staff $staff): array
    {
        return array_values(static::query()->where('staff_id', $staff->id)->orderBy('weekday')->orderBy('starts_at')->get()
            ->map(fn (self $hour): array => [
                'weekday' => $hour->weekday,
                'branch_id' => (int) $hour->branch_id,
                'starts_at' => $hour->starts_at,
                'ends_at' => $hour->ends_at,
            ])->all());
    }

    /**
     * Why the week can't be set, or null when it can: they aren't archived or
     * a trainer, each window lasts some time and is at a branch they work at,
     * and none overlaps another, the night from Sunday to Monday included.
     *
     * @param  list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>  $week
     */
    public static function refusalToSet(Staff $staff, array $week): ?ShiftRefused
    {
        if ($staff->trashed()) {
            return ShiftRefused::staffArchived();
        }

        if ($staff->role === StaffRole::Trainer) {
            return ShiftRefused::trainersKeepTrainerHours();
        }

        $theirBranches = $staff->branchesWorkedAt()->modelKeys();

        foreach ($week as $index => $window) {
            if (self::time($window['starts_at']) === self::time($window['ends_at'])) {
                return ShiftRefused::lastsNoTime('hours');
            }

            if (! in_array($window['branch_id'], $theirBranches, true)) {
                return ShiftRefused::notAtTheirBranch('hours');
            }

            foreach (array_slice($week, $index + 1) as $other) {
                if (self::overlap($window, $other)) {
                    return ShiftRefused::hoursOverlap();
                }
            }
        }

        return null;
    }

    /**
     * "07:00" or "07:00:00" as "07:00:00".
     */
    public static function time(string $time): string
    {
        return strlen($time) === 5 ? "{$time}:00" : $time;
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Whether two windows of the week share any time, counting one that runs
     * into the next morning, or from Sunday into Monday.
     *
     * @param  array{weekday: int, starts_at: string, ends_at: string, ...}  $one
     * @param  array{weekday: int, starts_at: string, ends_at: string, ...}  $other
     */
    private static function overlap(array $one, array $other): bool
    {
        [$starts, $ends] = self::minutesInTheWeek($one);
        [$otherStarts, $otherEnds] = self::minutesInTheWeek($other);

        foreach ([-7, 0, 7] as $days) {
            $shift = $days * self::MINUTES_A_DAY;

            if ($starts < $otherEnds + $shift && $otherStarts + $shift < $ends) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{weekday: int, starts_at: string, ends_at: string, ...}  $window
     * @return array{int, int} from Monday 00:00
     */
    private static function minutesInTheWeek(array $window): array
    {
        [$startHours, $startMinutes] = array_map('intval', explode(':', $window['starts_at']));
        [$endHours, $endMinutes] = array_map('intval', explode(':', $window['ends_at']));
        $day = ($window['weekday'] - 1) * self::MINUTES_A_DAY;
        $starts = $day + $startHours * 60 + $startMinutes;
        $ends = $day + $endHours * 60 + $endMinutes;

        return [$starts, $ends <= $starts ? $ends + self::MINUTES_A_DAY : $ends];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
        ];
    }
}
