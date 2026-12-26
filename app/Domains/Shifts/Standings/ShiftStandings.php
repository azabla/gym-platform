<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Standings;

use App\Domains\Organizations\Models\GymSuspension;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out where shifts stand (ADR 0079) from the clock-ins at their
 * branches: being in at any time during a shift counts as coming to it. Ask
 * for a whole list at once, so its clock-ins are looked up once.
 *
 * Nobody is late, leaves early or misses a shift that started while no screen
 * at the branch showed a code, so a gym may keep a rota without clocking in;
 * nor one during which the gym was paused, when nobody could clock in.
 */
final class ShiftStandings
{
    /**
     * @param  Collection<int, Shift>  $shifts  the gym's own, any staff and days
     * @return array<int, ShiftStanding> by shift id
     */
    public static function of(Organization $gym, Collection $shifts, CarbonImmutable $now): array
    {
        if ($shifts->isEmpty()) {
            return [];
        }

        $grace = ShiftSettings::of($gym)->late_after_minutes;
        $clockIns = self::clockInsAround($shifts);
        $screens = ClockInScreen::query()->whereIn('branch_id', $shifts->pluck('branch_id')->unique()->all())->get()->groupBy('branch_id');
        $pauses = GymSuspension::query()->where('suspended_at', '<', $shifts->max('ends_at'))->get();
        // Nobody could clock in once the gym's platform plan no longer included shifts (ADR 0081).
        $lastDay = app(Packages::class)->lastDayOf(Feature::Shifts, $gym);
        $standings = [];

        foreach ($shifts as $shift) {
            $theirs = ($clockIns->get($shift->staff_id) ?? collect())
                ->filter(fn (ClockIn $clockIn): bool => $clockIn->branch_id === $shift->branch_id && self::isFor($clockIn, $shift, $now));
            $isChecked = ($lastDay === null || $shift->day->lessThanOrEqualTo($lastDay))
                && ($screens->get($shift->branch_id) ?? collect())->contains(fn (ClockInScreen $screen): bool => $screen->workedAt($shift->starts_at))
                && ! $pauses->contains(fn (GymSuspension $pause): bool => $pause->suspended_at->lessThan($shift->ends_at) && ($pause->resumed_at === null || $pause->resumed_at->greaterThan($shift->starts_at)));

            $standings[$shift->id] = self::standingOf($shift, $theirs->sortBy('clocked_in_at')->values(), $isChecked, $grace, $now);
        }

        return $standings;
    }

    /**
     * The shifts going on now that nobody has come for, with who and where.
     *
     * @param  list<int>|null  $branchIds  every branch when null
     * @return Collection<int, Shift>
     */
    public static function lateNow(Organization $gym, ?array $branchIds, CarbonImmutable $now): Collection
    {
        $goingOn = Shift::query()
            ->onTheRota()
            ->where('starts_at', '<=', $now->utc())
            ->where('ends_at', '>', $now->utc())
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->with(['staff.user', 'branch'])
            ->orderBy('starts_at')
            ->get()
            ->toBase();
        $standings = self::of($gym, $goingOn, $now);

        return $goingOn->filter(fn (Shift $shift): bool => $standings[$shift->id]->state === ShiftState::Late)->values();
    }

    public static function on(Organization $gym, Shift $shift, CarbonImmutable $now): ShiftStanding
    {
        return self::of($gym, collect([$shift]), $now)[$shift->id];
    }

    /**
     * The shift each clock-in was for: one they were in during, or came for up
     * to two hours before; the first when there are several. Null when it was
     * extra, for none.
     *
     * @param  Collection<int, ClockIn>  $clockIns  the gym's own, any staff and days
     * @return array<int, Shift|null> by clock-in id
     */
    public static function shiftsOf(Collection $clockIns, CarbonImmutable $now): array
    {
        if ($clockIns->isEmpty()) {
            return [];
        }

        $shifts = Shift::query()
            ->onTheRota()
            ->whereIn('staff_id', $clockIns->pluck('staff_id')->unique()->all())
            ->where('ends_at', '>', $clockIns->min('clocked_in_at'))
            ->where('starts_at', '<=', self::lastStartFor($clockIns->sortByDesc(fn (ClockIn $clockIn): int => self::lastStartFor($clockIn, $now)->getTimestamp())->firstOrFail(), $now)->utc())
            ->orderBy('starts_at')
            ->get()
            ->toBase()
            ->groupBy('staff_id');

        return $clockIns->mapWithKeys(fn (ClockIn $clockIn): array => [
            $clockIn->id => ($shifts->get($clockIn->staff_id) ?? new Collection)->first(fn (Shift $shift): bool => $shift->branch_id === $clockIn->branch_id
                && $shift->ends_at->greaterThan($clockIn->clocked_in_at)
                && $shift->starts_at->lessThanOrEqualTo(self::lastStartFor($clockIn, $now))),
        ])->all();
    }

    /**
     * The latest a shift can start for the clock-in to be for it.
     */
    private static function lastStartFor(ClockIn $clockIn, CarbonImmutable $now): CarbonImmutable
    {
        return ($clockIn->clocked_out_at ?? $now)->max($clockIn->clocked_in_at->addHours(ClockIn::HOURS_BEFORE_A_SHIFT));
    }

    /**
     * Whether the clock-in is for the shift: they were in during it or, before
     * it starts, came for it within the last hours.
     */
    private static function isFor(ClockIn $clockIn, Shift $shift, CarbonImmutable $now): bool
    {
        if (! $shift->hasStarted($now)) {
            return $clockIn->clocked_out_at === null && $clockIn->clocked_in_at->greaterThanOrEqualTo($shift->starts_at->subHours(ClockIn::HOURS_BEFORE_A_SHIFT));
        }

        return $clockIn->clocked_in_at->lessThan($shift->ends_at)
            && ($clockIn->clocked_out_at === null || $clockIn->clocked_out_at->greaterThan($shift->starts_at));
    }

    /**
     * @param  Collection<int, ClockIn>  $clockIns  those for the shift, in order
     */
    private static function standingOf(Shift $shift, Collection $clockIns, bool $isChecked, int $grace, CarbonImmutable $now): ShiftStanding
    {
        $first = $clockIns->first();
        $last = $clockIns->last();
        $isOver = $shift->ends_at->lessThanOrEqualTo($now);

        if ($shift->taken_off_at !== null) {
            return new ShiftStanding(ShiftState::Off, $first?->clocked_in_at, $last?->clocked_out_at);
        }

        if ($first === null || $last === null) {
            $minutes = self::minutesPast($shift->starts_at, $now, $grace);

            return match (true) {
                $minutes === 0 && ! $isOver => new ShiftStanding(ShiftState::ToCome),
                ! $isChecked => new ShiftStanding(ShiftState::NotChecked),
                $isOver => new ShiftStanding(ShiftState::Missed),
                default => new ShiftStanding(ShiftState::Late, minutesLate: $minutes),
            };
        }

        return new ShiftStanding(
            state: match (true) {
                $isOver => ShiftState::Worked,
                $last->clocked_out_at === null => ShiftState::In,
                default => ShiftState::Out,
            },
            cameAt: $first->clocked_in_at,
            wentAt: $last->clocked_out_at,
            minutesLate: $isChecked ? self::minutesPast($shift->starts_at, $first->clocked_in_at, $grace) : 0,
            minutesEarly: $isChecked && $isOver && $last->clocked_out_at !== null ? self::minutesPast($last->clocked_out_at, $shift->ends_at, $grace) : 0,
        );
    }

    /**
     * How many whole minutes the moment is past the other, or 0 when the gym
     * lets that many pass.
     */
    private static function minutesPast(CarbonImmutable $expected, CarbonImmutable $moment, int $grace): int
    {
        $minutes = intdiv($moment->getTimestamp() - $expected->getTimestamp(), 60);

        return $minutes > $grace ? $minutes : 0;
    }

    /**
     * The clock-ins during the shifts or just before them, by staff member.
     *
     * @param  Collection<int, Shift>  $shifts
     * @return Collection<int, Collection<int, ClockIn>>
     */
    private static function clockInsAround(Collection $shifts): Collection
    {
        $from = $shifts->reduce(fn (?CarbonImmutable $from, Shift $shift): CarbonImmutable => $from === null ? $shift->starts_at : $from->min($shift->starts_at));
        $until = $shifts->reduce(fn (?CarbonImmutable $until, Shift $shift): CarbonImmutable => $until === null ? $shift->ends_at : $until->max($shift->ends_at));

        return ClockIn::query()
            ->whereIn('staff_id', $shifts->pluck('staff_id')->unique()->all())
            ->counted()
            ->during($from->subHours(ClockIn::HOURS_BEFORE_A_SHIFT), $until)
            ->get()
            ->toBase()
            ->groupBy('staff_id');
    }
}
