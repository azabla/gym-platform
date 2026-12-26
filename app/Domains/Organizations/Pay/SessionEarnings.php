<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Pay;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What trainers earned for the sessions they gave, for working out their pay
 * (ADR 0080). Training answers it; Payroll asks, and neither knows the other.
 */
interface SessionEarnings
{
    /**
     * Each trainer's sessions given in the gym's month and what they earned,
     * by staff id.
     *
     * @return array<int, array{sessions: int, earned: Money}>
     */
    public function inMonth(Organization $gym, CarbonImmutable $month): array;
}
