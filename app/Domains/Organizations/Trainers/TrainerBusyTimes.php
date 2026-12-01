<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Trainers;

use Carbon\CarbonImmutable;

/**
 * Something that takes up trainers' time, which tells the trainer calendar
 * when (ADR 0056). Training tells it of sessions and time off, Classes of
 * classes and the weekly timetable; neither knows the other.
 */
interface TrainerBusyTimes
{
    /**
     * When the trainer is taken between the moments.
     *
     * @return list<BusyTime>
     */
    public function busyBetween(int $trainerStaffId, CarbonImmutable $from, CarbonImmutable $until): array;

    /**
     * The days, from the first to the last (the gym's dates), the trainer is
     * off, as Y-m-d.
     *
     * @return list<string>
     */
    public function daysOffBetween(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array;
}
