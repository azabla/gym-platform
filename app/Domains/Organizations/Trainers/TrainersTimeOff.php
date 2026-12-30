<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Trainers;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * The time off trainers keep with their Trainer hours, which counts as leave
 * like anyone's (ADR 0085). Training answers it; Shifts asks, and neither
 * knows the other.
 */
interface TrainersTimeOff
{
    /**
     * What each day the trainer is off is for, by the day as Y-m-d: the time
     * off given last when two cover it.
     *
     * @return array<string, LeaveKind>
     */
    public function kindsBetween(int $trainerStaffId, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array;

    /**
     * Give the trainer the days off, cancelling the sessions booked on them
     * and telling their members, as when it is added with the Trainer hours.
     *
     * @throws DomainException when the days don't allow it
     */
    public function give(Staff $trainer, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?string $reason, LeaveKind $kind, Staff $by, CarbonImmutable $now): void;
}
