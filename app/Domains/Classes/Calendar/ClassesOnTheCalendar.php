<?php

declare(strict_types=1);

namespace App\Domains\Classes\Calendar;

use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Trainers\BusyTime;
use App\Domains\Organizations\Trainers\TrainerBusyTimes;
use Carbon\CarbonImmutable;

/**
 * Tells the trainer calendar (ADR 0056) of the classes trainers teach: those
 * made and not cancelled, and the weekly timetable's classes on days beyond
 * the two weeks already made, so nothing is booked over them in the meantime.
 */
final class ClassesOnTheCalendar implements TrainerBusyTimes
{
    public function busyBetween(int $trainerStaffId, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $busy = GroupClass::query()
            ->where('trainer_staff_id', $trainerStaffId)
            ->notCancelled()
            ->where('starts_at', '<', $until->utc())
            ->whereRaw('starts_at + make_interval(mins => minutes) > ?', [$from->utc()])
            ->orderBy('starts_at')
            ->get()
            ->map(fn (GroupClass $groupClass): BusyTime => new BusyTime(BusyTime::GROUP_CLASS, $groupClass->id, $groupClass->starts_at, $groupClass->starts_at->addMinutes($groupClass->minutes)))
            ->values()
            ->all();

        return [...$busy, ...$this->slotsNotMadeYet($trainerStaffId, $from, $until)];
    }

    public function daysOffBetween(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        return [];
    }

    /**
     * The weekly slots' classes during the time whose day has no class made
     * from the slot yet (beyond the two weeks made ahead).
     *
     * @return list<BusyTime>
     */
    private function slotsNotMadeYet(int $trainerStaffId, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $schedules = ClassSchedule::query()->with('branch')->where('trainer_staff_id', $trainerStaffId)->whereNull('stopped_at')->get();

        if ($schedules->isEmpty()) {
            return [];
        }

        $timezone = Organization::query()->findOrFail($schedules->first()->organization_id)->timezone;
        $firstDay = CarbonImmutable::parse($from->setTimezone($timezone)->subDay()->toDateString());
        $lastDay = CarbonImmutable::parse($until->setTimezone($timezone)->toDateString());
        $made = GroupClass::query()
            ->whereIn('class_schedule_id', $schedules->modelKeys())
            ->where('starts_at', '>=', CarbonImmutable::parse($firstDay->toDateString(), $timezone)->utc())
            ->where('starts_at', '<', CarbonImmutable::parse($lastDay->addDay()->toDateString(), $timezone)->utc())
            ->get(['class_schedule_id', 'starts_at'])
            ->map(fn (GroupClass $groupClass): string => $groupClass->class_schedule_id.'|'.$groupClass->starts_at->setTimezone($timezone)->toDateString())
            ->all();
        $busy = [];

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            foreach ($schedules as $schedule) {
                if ($schedule->weekday !== $day->isoWeekday() || $day->lessThan($schedule->starts_on) || ($schedule->ends_on !== null && $day->greaterThan($schedule->ends_on))
                    || $schedule->branch->windowOn($day) === null || in_array($schedule->id.'|'.$day->toDateString(), $made, true)) {
                    continue;
                }

                $startsAt = CarbonImmutable::parse("{$day->toDateString()} {$schedule->starts_at}", $timezone)->utc();
                $time = new BusyTime(BusyTime::SLOT, $schedule->id, $startsAt, $startsAt->addMinutes($schedule->minutes));

                if ($time->overlaps($from, $until)) {
                    $busy[] = $time;
                }
            }
        }

        return $busy;
    }
}
