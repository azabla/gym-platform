<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Standings\HoursWorked;
use App\Domains\Shifts\Standings\StaffHours;
use Carbon\CarbonImmutable;

/**
 * What each person worked in the period (ADR 0079), from their clock-ins:
 * the shifts that are over, the hours, and how often they were late, left
 * early or didn't come. Staff at the branches who worked none are listed with
 * zeros.
 */
final class HoursReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'staff-hours';
    }

    public function headings(): array
    {
        return ['Staff member', 'Role', 'Shifts', 'Hours on the rota', 'Hours worked', 'Of which extra', 'Times late', 'Minutes late', 'Times left early', 'Minutes left early', 'Missed', 'To check'];
    }

    public function rows(): iterable
    {
        $hours = StaffHours::between($this->period->gym, $this->period->from, $this->period->to, $this->period->branchIds, CarbonImmutable::now());
        $staff = Staff::query()->withTrashed()->with('user')
            ->where(fn ($query) => $query
                ->whereIn('id', array_keys($hours))
                ->orWhere(fn ($query) => $query->whereNull('deleted_at')->whereIn('id', Staff::query()->atAnyOfBranches($this->period->branchIds)->select('id'))))
            ->get()
            ->sortBy(fn (Staff $staff): string => (string) $staff->user?->name);

        foreach ($staff as $person) {
            $worked = $hours[$person->id] ?? new HoursWorked;

            yield [
                (string) $person->user?->name,
                $person->role->value,
                (string) $worked->shifts,
                self::inHours($worked->plannedMinutes),
                self::inHours($worked->workedMinutes),
                self::inHours($worked->extraMinutes),
                (string) $worked->timesLate,
                (string) $worked->lateMinutes,
                (string) $worked->timesLeftEarly,
                (string) $worked->earlyMinutes,
                (string) $worked->missed,
                (string) $worked->toCheck,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->period->gym;
    }

    protected function describeDays(): string
    {
        return $this->period->describe();
    }

    /**
     * "7.50" for seven and a half, so a spreadsheet can add them up.
     */
    private static function inHours(int $minutes): string
    {
        return number_format($minutes / 60, 2, '.', '');
    }
}
