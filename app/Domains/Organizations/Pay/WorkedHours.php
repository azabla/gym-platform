<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Pay;

use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * The hours staff worked, for working out their pay (ADR 0080). Shifts
 * answers it; Payroll asks, and neither knows the other.
 */
interface WorkedHours
{
    /**
     * What everyone's shifts and clock-ins on the gym's days come to, both
     * days included, by staff id, for those with any; one person's alone when
     * they are given.
     *
     * @return array<int, PersonHours>
     */
    public function between(Organization $gym, CarbonImmutable $firstDay, CarbonImmutable $lastDay, CarbonImmutable $now, ?int $staffId = null): array;
}
