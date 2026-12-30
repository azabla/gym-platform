<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Leave;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Trainers\BusyTime;
use App\Domains\Organizations\Trainers\TrainerCalendar;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;

/**
 * What time off would mean (ADR 0085), for whoever asks for it and whoever
 * answers: the days it takes and what is left after them, who else is off,
 * and a trainer's sessions and classes on them.
 */
final readonly class LeaveFacts
{
    /**
     * @param  int  $days  days they would have worked
     * @param  int  $minutes  the hours on them, zero for someone with no week set
     * @param  array<string, int>  $leftAfter  annual days left after it, by the last day of each leave year it touches; none unless it is annual leave
     * @param  int  $sessions  a trainer's sessions booked or asked for, which it would cancel
     * @param  int  $classes  a trainer's classes, which would need another trainer
     */
    private function __construct(
        public int $days,
        public int $minutes,
        public array $leftAfter,
        public int $sessions,
        public int $classes,
    ) {}

    public static function of(Staff $person, LeaveKind $kind, CarbonImmutable $startsOn, CarbonImmutable $endsOn): self
    {
        $gym = Organization::query()->findOrFail($person->organization_id);
        $planned = Rota::minutesPlanned($person, $startsOn, $endsOn);
        $busy = $person->role !== StaffRole::Trainer ? [] : app(TrainerCalendar::class)->busyBetween(
            $person->id,
            CarbonImmutable::parse($startsOn->toDateString(), $gym->timezone)->utc(),
            CarbonImmutable::parse($endsOn->addDay()->toDateString(), $gym->timezone)->utc(),
        );
        $classes = count(array_filter($busy, fn (BusyTime $time): bool => $time->isAClass()));

        return new self(
            days: count($planned),
            minutes: array_sum($planned),
            leftAfter: $kind === LeaveKind::Annual ? self::leftAfter($gym, $person, array_keys($planned)) : [],
            sessions: count($busy) - $classes,
            classes: $classes,
        );
    }

    /**
     * Whether it takes more annual days than they have.
     */
    public function goesOver(): bool
    {
        return $this->leftAfter !== [] && min($this->leftAfter) < 0;
    }

    /**
     * The names of the others who work at any of the person's branches and
     * are off on any of the days.
     *
     * @return list<string>
     */
    public static function othersOff(Staff $person, CarbonImmutable $startsOn, CarbonImmutable $endsOn): array
    {
        $others = Staff::query()->with('user')->atAnyOfBranches($person->limitedToBranchIds())->whereKeyNot($person->id)->get();
        $off = StaffTimeOff::query()->overlapping($startsOn, $endsOn)->pluck('staff_id')->map(fn (mixed $id): int => (int) $id)->all();

        return array_values($others
            ->filter(fn (Staff $other): bool => in_array($other->id, $off, true)
                || ($other->role === StaffRole::Trainer && app(TrainerCalendar::class)->daysOffBetween($other->id, $startsOn, $endsOn) !== []))
            ->map(fn (Staff $other): string => (string) $other->user?->name)
            ->sort()
            ->all());
    }

    /**
     * @param  list<string>  $days
     * @return array<string, int>
     */
    private static function leftAfter(Organization $gym, Staff $person, array $days): array
    {
        $year = GymRules::of($gym)->leaveYear();
        $taken = array_count_values(array_map(fn (string $day): string => $year->around(CarbonImmutable::parse($day))[1]->toDateString(), $days));
        $left = [];

        foreach ($taken as $lastDay => $count) {
            $left[$lastDay] = LeaveBalances::ofOne($gym, $person, CarbonImmutable::parse($lastDay))->left() - $count;
        }

        return $left;
    }
}
