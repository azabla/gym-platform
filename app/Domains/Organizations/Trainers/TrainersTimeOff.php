<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Trainers;

use App\Domains\Organizations\Enums\LeaveKind;
use Carbon\CarbonImmutable;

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
}
