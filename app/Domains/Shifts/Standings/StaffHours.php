<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Standings;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Adds up everyone's hours over some of the gym's days (ADR 0079), for the
 * Hours page, its CSV and the API. A shift counts once it is over, on the day
 * it starts; time in counts once they clocked out, on the day they came.
 */
final class StaffHours
{
    /**
     * @param  list<int>|null  $branchIds  every branch when null
     * @param  int|null  $staffId  one person alone
     * @return array<int, HoursWorked> by staff id, for those with any
     */
    public static function between(Organization $gym, CarbonImmutable $firstDay, CarbonImmutable $lastDay, ?array $branchIds, CarbonImmutable $now, ?int $staffId = null): array
    {
        $shifts = Shift::query()
            ->onTheRota()
            ->onDays($firstDay, $lastDay)
            ->where('ends_at', '<=', $now->utc())
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($staffId !== null, fn ($query) => $query->where('staff_id', $staffId))
            ->get()
            ->toBase();
        $clockIns = ClockIn::query()
            ->counted()
            ->whereNotNull('clocked_out_at')
            ->where('clocked_in_at', '>=', CarbonImmutable::parse($firstDay->toDateString(), $gym->timezone)->utc())
            ->where('clocked_in_at', '<', CarbonImmutable::parse($lastDay->addDay()->toDateString(), $gym->timezone)->utc())
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($staffId !== null, fn ($query) => $query->where('staff_id', $staffId))
            ->get()
            ->toBase();
        $standings = ShiftStandings::of($gym, $shifts, $now);
        $itsShift = ShiftStandings::shiftsOf($clockIns, $now);
        $shiftsBy = $shifts->groupBy('staff_id');
        $clockInsBy = $clockIns->groupBy('staff_id');
        $hours = [];

        foreach ($shiftsBy->keys()->merge($clockInsBy->keys())->unique() as $id) {
            $hours[(int) $id] = self::add($shiftsBy->get($id) ?? new Collection, $clockInsBy->get($id) ?? new Collection, $standings, $itsShift);
        }

        return $hours;
    }

    /**
     * The people a list of hours shows: the staff at the branches, by name,
     * and whoever has any there, archived since or moved to another branch.
     *
     * @param  list<int>|null  $branchIds  every branch when null
     * @param  array<int, HoursWorked>  $hours
     * @return Builder<Staff>
     */
    public static function people(?array $branchIds, array $hours): Builder
    {
        return Staff::query()->withTrashed()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', array_keys($hours))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('deleted_at')
                    ->whereIn('id', Staff::query()->atAnyOfBranches($branchIds)->select('id'))))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'));
    }

    /**
     * @param  Collection<int, Shift>  $shifts
     * @param  Collection<int, ClockIn>  $clockIns
     * @param  array<int, ShiftStanding>  $standings
     * @param  array<int, Shift|null>  $itsShift
     */
    private static function add(Collection $shifts, Collection $clockIns, array $standings, array $itsShift): HoursWorked
    {
        $of = $shifts->map(fn (Shift $shift): ShiftStanding => $standings[$shift->id]);

        return new HoursWorked(
            shifts: $shifts->count(),
            plannedMinutes: (int) $shifts->sum(fn (Shift $shift): int => $shift->minutes()),
            workedMinutes: (int) $clockIns->sum(fn (ClockIn $clockIn): int => $clockIn->minutes()),
            extraMinutes: (int) $clockIns->filter(fn (ClockIn $clockIn): bool => $itsShift[$clockIn->id] === null)->sum(fn (ClockIn $clockIn): int => $clockIn->minutes()),
            timesLate: $of->filter(fn (ShiftStanding $standing): bool => $standing->minutesLate > 0)->count(),
            lateMinutes: (int) $of->sum(fn (ShiftStanding $standing): int => $standing->minutesLate),
            timesLeftEarly: $of->filter(fn (ShiftStanding $standing): bool => $standing->minutesEarly > 0)->count(),
            earlyMinutes: (int) $of->sum(fn (ShiftStanding $standing): int => $standing->minutesEarly),
            missed: $of->filter(fn (ShiftStanding $standing): bool => $standing->state === ShiftState::Missed)->count(),
            toCheck: $clockIns->filter(fn (ClockIn $clockIn): bool => $clockIn->isToCheck())->count(),
            missedMinutes: (int) $shifts->filter(fn (Shift $shift): bool => $standings[$shift->id]->state === ShiftState::Missed)->sum(fn (Shift $shift): int => $shift->minutes()),
        );
    }
}
