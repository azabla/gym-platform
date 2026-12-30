<?php

declare(strict_types=1);

namespace App\Domains\Training\Calendar;

use App\Domains\Organizations\Trainers\TrainersTimeOff;
use App\Domains\Training\Models\TrainerTimeOff;
use Carbon\CarbonImmutable;

/**
 * Tells the days of leave (ADR 0085) of the time off trainers have (ADR 0054).
 */
final class TimeOffOfTrainers implements TrainersTimeOff
{
    public function kindsBetween(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $kinds = [];

        $timeOff = TrainerTimeOff::query()
            ->where('trainer_staff_id', $trainerStaffId)
            ->whereNotNull('kind')
            ->where('starts_on', '<=', $lastDay->toDateString())
            ->where('ends_on', '>=', $firstDay->toDateString())
            ->orderBy('id')
            ->get();

        foreach ($timeOff as $days) {
            for ($day = $days->starts_on->max($firstDay); $day->lessThanOrEqualTo($days->ends_on->min($lastDay)); $day = $day->addDay()) {
                if ($days->kind !== null) {
                    $kinds[$day->toDateString()] = $days->kind;
                }
            }
        }

        return $kinds;
    }
}
