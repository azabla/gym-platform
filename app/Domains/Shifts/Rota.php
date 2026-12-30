<?php

declare(strict_types=1);

namespace App\Domains\Shifts;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Trainers\TrainerCalendar;
use App\Domains\Organizations\Trainers\TrainerWeeks;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Makes each person's shifts from their week (ADR 0079), four weeks ahead:
 * the hours set for them or, for a trainer, their Trainer hours. A day they
 * are off, or their branch is closed all day, has none, and a day changed by
 * hand is left as it is. Making them again changes only what is different, so
 * it runs every day and after anything that moves them.
 */
final class Rota
{
    /** How many days ahead shifts are made, today included. */
    public const DAYS_AHEAD = 28;

    /**
     * Bring the staff member's shifts still to come up to date. Shifts that
     * have started are never touched. Returns how many were made. A gym whose
     * platform plan doesn't include shifts has none to come (ADR 0081); they
     * are made again once it does.
     */
    public static function make(Staff $staff, CarbonImmutable $now): int
    {
        return DB::transaction(function () use ($staff, $now): int {
            $staff = self::lock($staff);
            $gym = Organization::query()->findOrFail($staff->organization_id);

            if (! app(Packages::class)->includes(Feature::Shifts, $gym)) {
                Shift::query()->where('staff_id', $staff->id)->where('starts_at', '>', $now->utc())->delete();

                return 0;
            }

            $planned = $staff->trashed() ? [] : self::planFor($staff, $gym->today(), self::lastDay($gym), $gym->timezone, self::daysOffOf($staff, $gym->today(), self::lastDay($gym)));

            $theirs = Shift::query()->where('staff_id', $staff->id)->where('ends_at', '>', $now->utc())->orderBy('starts_at')->get();
            $changedDays = Shift::query()->where('staff_id', $staff->id)->where('day', '>=', $gym->today()->toDateString())->whereNotNull('changed_at')->get()
                ->map(fn (Shift $shift): string => $shift->day->toDateString())->all();
            $staying = [];

            foreach ($theirs as $shift) {
                $key = self::key($shift->branch_id, $shift->starts_at, $shift->ends_at);

                if ($shift->starts_at->greaterThan($now) && ! in_array($shift->day->toDateString(), $changedDays, true) && ! isset($planned[$key])) {
                    $shift->delete();

                    continue;
                }

                unset($planned[$key]);
                $staying[] = $shift;
            }

            $made = 0;

            foreach ($planned as $plan) {
                $clashes = collect($staying)->contains(fn (Shift $shift): bool => $shift->taken_off_at === null && $shift->overlaps($plan['starts_at'], $plan['ends_at']));

                if ($clashes || $plan['starts_at']->lessThanOrEqualTo($now) || in_array($plan['day'], $changedDays, true)) {
                    continue;
                }

                $shift = new Shift;
                $shift->forceFill([...$plan, 'organization_id' => $staff->organization_id, 'staff_id' => $staff->id])->save();
                $made++;
            }

            return $made;
        });
    }

    /**
     * Hold the staff member's rota until the transaction ends, so two people
     * can't change it at once.
     */
    public static function lock(Staff $staff): Staff
    {
        return Staff::query()->withTrashed()->whereKey($staff->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The last day shifts are made for.
     */
    public static function lastDay(Organization $gym): CarbonImmutable
    {
        return $gym->today()->addDays(self::DAYS_AHEAD - 1);
    }

    /**
     * Whether the staff member is off on the day, by the rota's time off or a
     * trainer's own.
     */
    public static function isOff(Staff $staff, CarbonImmutable $day): bool
    {
        return in_array($day->toDateString(), self::daysOffOf($staff, $day, $day), true);
    }

    /**
     * The days the staff member works from the first to the last, leaving out
     * days off, with how many minutes: what a day of leave takes (ADR 0085).
     * A day changed by hand, or whose shifts have started, counts as it was;
     * the others follow their week now. Someone with no week set works every
     * day but Sunday, for no known minutes.
     *
     * @return array<string, int>
     */
    public static function minutesPlanned(Staff $staff, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $minutes = [];

        if (self::weekOf($staff) === []) {
            for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
                if (! $day->isSunday()) {
                    $minutes[$day->toDateString()] = 0;
                }
            }
        }

        $timezone = Organization::query()->findOrFail($staff->organization_id)->timezone;

        foreach (self::planFor($staff, $firstDay, $lastDay, $timezone, []) as $plan) {
            $minutes[$plan['day']] = ($minutes[$plan['day']] ?? 0) + (int) $plan['starts_at']->diffInMinutes($plan['ends_at']);
        }

        $daysAsMade = Shift::query()->where('staff_id', $staff->id)->onDays($firstDay, $lastDay)->get()
            ->groupBy(fn (Shift $shift): string => $shift->day->toDateString())
            ->filter(fn (Collection $shifts): bool => $shifts->contains(fn (Shift $shift): bool => $shift->changed_at !== null || $shift->hasStarted(CarbonImmutable::now())));

        foreach ($daysAsMade as $day => $shifts) {
            unset($minutes[$day]);
            $worked = $shifts->filter(fn (Shift $shift): bool => $shift->taken_off_at === null || $shift->staff_time_off_id !== null);

            if ($worked->isNotEmpty()) {
                $minutes[$day] = (int) $worked->sum(fn (Shift $shift): int => $shift->minutes());
            }
        }

        ksort($minutes);

        return $minutes;
    }

    /**
     * When a shift from and until the times on the day starts and ends, in
     * UTC. Until earlier than from means the next morning.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function moments(CarbonImmutable $day, string $from, string $until, string $timezone): array
    {
        $startsAt = CarbonImmutable::parse("{$day->toDateString()} {$from}", $timezone);
        $endsAt = CarbonImmutable::parse("{$day->toDateString()} {$until}", $timezone);

        return [$startsAt->utc(), ($endsAt->lessThanOrEqualTo($startsAt) ? $endsAt->addDay() : $endsAt)->utc()];
    }

    /**
     * The shifts the staff member's week gives them on the days, by key,
     * but for the days off.
     *
     * @param  list<string>  $daysOff
     * @return array<string, array{branch_id: int, day: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    private static function planFor(Staff $staff, CarbonImmutable $firstDay, CarbonImmutable $lastDay, string $timezone, array $daysOff): array
    {
        $theirBranches = $staff->branchesWorkedAt()->modelKeys();
        $week = array_filter(self::weekOf($staff), fn (array $window): bool => in_array($window['branch_id'], $theirBranches, true));

        if ($week === []) {
            return [];
        }

        $closures = BranchClosure::query()->whereIn('branch_id', array_column($week, 'branch_id'))->overlapping($firstDay, $lastDay)->get()
            ->filter(fn (BranchClosure $closure): bool => $closure->isClosedAllDay());
        $planned = [];

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            if (in_array($day->toDateString(), $daysOff, true)) {
                continue;
            }

            foreach ($week as $window) {
                if ($window['weekday'] !== $day->isoWeekday()
                    || $closures->contains(fn (BranchClosure $closure): bool => (int) $closure->branch_id === $window['branch_id'] && $closure->covers($day))) {
                    continue;
                }

                [$startsAt, $endsAt] = self::moments($day, $window['starts_at'], $window['ends_at'], $timezone);
                $planned[self::key($window['branch_id'], $startsAt, $endsAt)] = [
                    'branch_id' => $window['branch_id'],
                    'day' => $day->toDateString(),
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                ];
            }
        }

        return $planned;
    }

    /**
     * @return list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>
     */
    private static function weekOf(Staff $staff): array
    {
        if ($staff->role === StaffRole::Trainer) {
            return app(TrainerWeeks::class)->weekOf($staff->id);
        }

        return StaffHour::weekOf($staff);
    }

    /**
     * The days off of both kinds, as someone may have become a trainer, or
     * stopped being one, since they were given.
     *
     * @return list<string>
     */
    public static function daysOffOf(Staff $staff, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $days = app(TrainerCalendar::class)->daysOffBetween($staff->id, $firstDay, $lastDay);

        foreach (StaffTimeOff::query()->where('staff_id', $staff->id)->overlapping($firstDay, $lastDay)->get() as $timeOff) {
            for ($day = $timeOff->starts_on->max($firstDay); $day->lessThanOrEqualTo($timeOff->ends_on->min($lastDay)); $day = $day->addDay()) {
                $days[] = $day->toDateString();
            }
        }

        return array_values(array_unique($days));
    }

    private static function key(int $branchId, CarbonImmutable $startsAt, CarbonImmutable $endsAt): string
    {
        return "{$branchId}|{$startsAt->getTimestamp()}|{$endsAt->getTimestamp()}";
    }
}
