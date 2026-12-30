<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Leave;

use App\Domains\Organizations\Enums\LeaveKind;
use Carbon\CarbonImmutable;

/**
 * One person's leave in one leave year (ADR 0085): the days they have, and
 * those taken or already given for later in it, by kind.
 */
final readonly class LeaveBalance
{
    /**
     * @param  int|null  $ownDays  their own days every year, null when they have the gym's
     * @param  array<string, int>  $taken  days by LeaveKind value
     */
    public function __construct(
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public int $gymDays,
        public ?int $ownDays,
        public int $extraDays,
        private array $taken,
    ) {}

    public function allowed(): int
    {
        return ($this->ownDays ?? $this->gymDays) + $this->extraDays;
    }

    public function taken(LeaveKind $kind): int
    {
        return $this->taken[$kind->value] ?? 0;
    }

    /**
     * Annual days left, below zero when more were given than they have.
     */
    public function left(): int
    {
        return $this->allowed() - $this->taken(LeaveKind::Annual);
    }
}
