<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Standings;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Pay\PersonHours;
use App\Domains\Organizations\Pay\WorkedHours;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tells staff pay (ADR 0080) of the hours worked, as the Hours page counts
 * them. The rota of the days counts whole, also shifts still to come and
 * those they had off, so an hour of a salary is worth the same all month.
 */
final class HoursForPay implements WorkedHours
{
    public function between(Organization $gym, CarbonImmutable $firstDay, CarbonImmutable $lastDay, CarbonImmutable $now, ?int $staffId = null): array
    {
        $rota = Shift::query()
            ->onDays($firstDay, $lastDay)
            ->where(fn (Builder $query) => $query->whereNull('taken_off_at')->orWhereNotNull('staff_time_off_id'))
            ->when($staffId !== null, fn (Builder $query) => $query->where('staff_id', $staffId))
            ->groupBy('staff_id')
            ->selectRaw('staff_id, SUM(EXTRACT(EPOCH FROM ends_at - starts_at) / 60)::int AS minutes')
            ->toBase()
            ->pluck('minutes', 'staff_id')
            ->map(fn (mixed $minutes): int => (int) $minutes)
            ->all();
        $worked = StaffHours::between($gym, $firstDay, $lastDay, null, $now, $staffId);
        $hours = [];

        foreach (array_keys($rota + $worked) as $id) {
            $theirs = $worked[$id] ?? new HoursWorked;

            $hours[$id] = new PersonHours(
                rotaMinutes: $rota[$id] ?? 0,
                workedMinutes: $theirs->workedMinutes,
                extraMinutes: $theirs->extraMinutes,
                missedShifts: $theirs->missed,
                missedMinutes: $theirs->missedMinutes,
                timesLateOrEarly: $theirs->timesLate + $theirs->timesLeftEarly,
                lateOrEarlyMinutes: $theirs->lateMinutes + $theirs->earlyMinutes,
                toCheck: $theirs->toCheck,
            );
        }

        return $hours;
    }
}
