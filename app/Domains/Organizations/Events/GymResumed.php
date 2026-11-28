<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Events;

use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A paused gym was resumed after being shut for at least one of its days,
 * once the transaction commits: the first and last day it was paused, as the
 * gym's dates, so memberships can be extended by them (ADR 0048).
 */
final class GymResumed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Organization $gym,
        public readonly CarbonImmutable $firstPausedDay,
        public readonly CarbonImmutable $lastPausedDay,
    ) {}

    public function days(): int
    {
        return (int) $this->firstPausedDay->diffInDays($this->lastPausedDay) + 1;
    }
}
