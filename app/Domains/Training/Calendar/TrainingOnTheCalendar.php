<?php

declare(strict_types=1);

namespace App\Domains\Training\Calendar;

use App\Domains\Organizations\Trainers\BusyTime;
use App\Domains\Organizations\Trainers\TrainerBusyTimes;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;

/**
 * Tells the trainer calendar (ADR 0056) of trainers' personal training
 * sessions, booked or asked for, and of their time off.
 */
final class TrainingOnTheCalendar implements TrainerBusyTimes
{
    public function busyBetween(int $trainerStaffId, CarbonImmutable $from, CarbonImmutable $until): array
    {
        return TrainingSession::query()
            ->where('trainer_staff_id', $trainerStaffId)
            ->overlapping($from, $until)
            ->orderBy('starts_at')
            ->get()
            ->map(fn (TrainingSession $session): BusyTime => new BusyTime(BusyTime::SESSION, $session->id, $session->starts_at, $session->endsAt()))
            ->values()
            ->all();
    }

    public function daysOffBetween(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $days = [];
        $timesOff = TrainerTimeOff::query()
            ->where('trainer_staff_id', $trainerStaffId)
            ->where('starts_on', '<=', $lastDay->toDateString())
            ->where('ends_on', '>=', $firstDay->toDateString())
            ->get();

        foreach ($timesOff as $timeOff) {
            $day = $timeOff->starts_on->greaterThan($firstDay) ? $timeOff->starts_on : CarbonImmutable::parse($firstDay->toDateString());
            $last = $timeOff->ends_on->lessThan($lastDay) ? $timeOff->ends_on : CarbonImmutable::parse($lastDay->toDateString());

            for (; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
                $days[] = $day->toDateString();
            }
        }

        return $days;
    }
}
