<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Standings;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Pay\PersonHours;
use App\Domains\Organizations\Pay\WorkedHours;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Tells staff pay (ADR 0080) of the hours worked, as the Hours page counts
 * them. The rota of the days counts whole, also shifts still to come and
 * those they had off, so an hour of a salary is worth the same all month:
 * leave keeps the minutes of the shifts it took (ADR 0085).
 */
final class HoursForPay implements WorkedHours
{
    public function between(Organization $gym, CarbonImmutable $firstDay, CarbonImmutable $lastDay, CarbonImmutable $now, ?int $staffId = null): array
    {
        $rota = Shift::query()
            ->onDays($firstDay, $lastDay)
            ->where(fn (Builder $query) => $query->whereNull('taken_off_at')
                // Time off from before leave was counted keeps its shifts.
                ->orWhere(fn (Builder $query) => $query->whereNotNull('staff_time_off_id')->whereNotExists(LeaveDay::query()->withoutGlobalScopes()->selectRaw('1')
                    ->whereColumn('leave_days.organization_id', 'shifts.organization_id')
                    ->whereColumn('leave_days.staff_id', 'shifts.staff_id')
                    ->whereColumn('leave_days.day', 'shifts.day'))))
            ->when($staffId !== null, fn (Builder $query) => $query->where('staff_id', $staffId))
            ->groupBy('staff_id')
            ->selectRaw('staff_id, SUM(EXTRACT(EPOCH FROM ends_at - starts_at) / 60)::int AS minutes')
            ->toBase()
            ->pluck('minutes', 'staff_id')
            ->map(fn (mixed $minutes): int => (int) $minutes)
            ->all();
        $leave = LeaveDay::query()
            ->whereBetween('day', [$firstDay->toDateString(), $lastDay->toDateString()])
            ->when($staffId !== null, fn (Builder $query) => $query->where('staff_id', $staffId))
            ->get()
            ->toBase()
            ->groupBy('staff_id');
        $worked = StaffHours::between($gym, $firstDay, $lastDay, null, $now, $staffId);
        $hours = [];

        foreach (array_keys($rota + $worked + $leave->all()) as $id) {
            $theirs = $worked[$id] ?? new HoursWorked;
            $daysOff = $leave->get($id) ?? new Collection;
            $unpaid = $daysOff->filter(fn (LeaveDay $day): bool => $day->kind === LeaveKind::Unpaid);

            $hours[$id] = new PersonHours(
                rotaMinutes: ($rota[$id] ?? 0) + (int) $daysOff->sum(fn (LeaveDay $day): int => $day->minutes),
                workedMinutes: $theirs->workedMinutes,
                extraMinutes: $theirs->extraMinutes,
                missedShifts: $theirs->missed,
                missedMinutes: $theirs->missedMinutes,
                timesLateOrEarly: $theirs->timesLate + $theirs->timesLeftEarly,
                lateOrEarlyMinutes: $theirs->lateMinutes + $theirs->earlyMinutes,
                toCheck: $theirs->toCheck,
                unpaidDays: $unpaid->count(),
                unpaidMinutes: (int) $unpaid->sum(fn (LeaveDay $day): int => $day->minutes),
            );
        }

        return $hours;
    }
}
