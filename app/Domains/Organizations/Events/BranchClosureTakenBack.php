<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Staff took back a closure, so the branch keeps its usual hours those days
 * (ADR 0039), and whether its members had been told about it and it hadn't
 * ended, so they hear of this too. The closure is gone by the time this is
 * heard, so its days come with it.
 */
final class BranchClosureTakenBack implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $branchId,
        public readonly string $startsOn,
        public readonly string $endsOn,
        public readonly bool $membersKnew,
    ) {}
}
