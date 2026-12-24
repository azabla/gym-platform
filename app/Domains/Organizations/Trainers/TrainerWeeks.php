<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Trainers;

/**
 * The weekly hours trainers keep, which are also their shifts (ADR 0079).
 * Training answers it; the rota asks, and neither knows the other.
 */
interface TrainerWeeks
{
    /**
     * The trainer's week, none when they have no set hours: weekdays from 1
     * (Monday), times as "HH:MM:SS" in the gym's time zone.
     *
     * @return list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>
     */
    public function weekOf(int $trainerStaffId): array;
}
