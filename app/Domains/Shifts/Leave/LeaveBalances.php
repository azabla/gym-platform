<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Leave;

use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\LeaveAllowance;
use App\Domains\Shifts\Models\LeaveDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out the leave of many people at once (ADR 0085), in the gym's leave
 * year a day falls in. Nothing of it is stored, so changing the gym's number
 * or when its year starts changes what is left.
 */
final class LeaveBalances
{
    /**
     * @param  list<int>  $staffIds
     * @return array<int, LeaveBalance> by staff id, one for everyone asked about
     */
    public static function of(Organization $gym, array $staffIds, CarbonImmutable $day): array
    {
        $rules = GymRules::of($gym);
        [$startsOn, $endsOn] = $rules->leaveYear()->around($day);

        $allowances = LeaveAllowance::query()->whereIn('staff_id', $staffIds)->get()->toBase()->groupBy('staff_id');
        $taken = LeaveDay::query()
            ->whereIn('staff_id', $staffIds)
            ->whereBetween('day', [$startsOn->toDateString(), $endsOn->toDateString()])
            ->groupBy('staff_id', 'kind')
            ->selectRaw('staff_id, kind, COUNT(*) AS days')
            ->toBase()
            ->get()
            ->groupBy('staff_id');
        $balances = [];

        foreach ($staffIds as $staffId) {
            $theirs = $allowances->get($staffId) ?? new Collection;

            $balances[$staffId] = new LeaveBalance(
                startsOn: $startsOn,
                endsOn: $endsOn,
                gymDays: $rules->annual_leave_days,
                ownDays: $theirs->first(fn (LeaveAllowance $one): bool => $one->extra_in_year_of === null)?->days,
                extraDays: (int) $theirs->filter(fn (LeaveAllowance $one): bool => $one->extra_in_year_of !== null && $one->extra_in_year_of->betweenIncluded($startsOn, $endsOn))->sum('days'),
                taken: ($taken->get($staffId) ?? new Collection)->mapWithKeys(fn (object $row): array => [(string) $row->kind => (int) $row->days])->all(),
            );
        }

        return $balances;
    }

    public static function ofOne(Organization $gym, Staff $person, CarbonImmutable $day): LeaveBalance
    {
        return self::of($gym, [$person->id], $day)[$person->id];
    }
}
