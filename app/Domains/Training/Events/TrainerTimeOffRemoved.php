<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A trainer's time off was removed, so they work on those days again (ADR
 * 0054). Dispatched once the transaction commits.
 */
final class TrainerTimeOffRemoved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Staff $trainer,
        public readonly CarbonImmutable $startsOn,
        public readonly CarbonImmutable $endsOn,
    ) {}
}
