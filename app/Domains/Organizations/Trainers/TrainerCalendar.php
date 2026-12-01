<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Trainers;

use Carbon\CarbonImmutable;

/**
 * Everything a trainer is taken by, from every part of the app that books
 * them (ADR 0056), so no trainer is put in two places at once. The app wires
 * in its sources (TrainerBusyTimes); this knows none of them by name.
 */
final class TrainerCalendar
{
    /**
     * @param  iterable<TrainerBusyTimes>  $sources
     */
    public function __construct(private readonly iterable $sources) {}

    /**
     * When the trainer is taken between the moments, earliest first, leaving
     * out the things named by key (the one being changed).
     *
     * @param  list<string>  $leavingOut
     * @return list<BusyTime>
     */
    public function busyBetween(int $trainerStaffId, CarbonImmutable $from, CarbonImmutable $until, array $leavingOut = []): array
    {
        $busy = [];

        foreach ($this->sources as $source) {
            foreach ($source->busyBetween($trainerStaffId, $from, $until) as $time) {
                if (! in_array($time->key(), $leavingOut, true)) {
                    $busy[] = $time;
                }
            }
        }

        usort($busy, fn (BusyTime $a, BusyTime $b): int => $a->startsAt->getTimestamp() <=> $b->startsAt->getTimestamp());

        return $busy;
    }

    /**
     * The first thing taking the trainer during the time, or null when they
     * are free then.
     *
     * @param  list<string>  $leavingOut
     */
    public function clashWith(int $trainerStaffId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, array $leavingOut = []): ?BusyTime
    {
        foreach ($this->busyBetween($trainerStaffId, $startsAt, $endsAt, $leavingOut) as $time) {
            if ($time->overlaps($startsAt, $endsAt)) {
                return $time;
            }
        }

        return null;
    }

    /**
     * The days the trainer is off, from the first to the last, as Y-m-d.
     *
     * @return list<string>
     */
    public function daysOffBetween(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $days = [];

        foreach ($this->sources as $source) {
            $days = [...$days, ...$source->daysOffBetween($trainerStaffId, $firstDay, $lastDay)];
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /**
     * Whether the trainer is off on the day.
     */
    public function isOff(int $trainerStaffId, CarbonImmutable $day): bool
    {
        return $this->daysOffBetween($trainerStaffId, $day, $day) !== [];
    }
}
