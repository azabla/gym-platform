<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Events;

use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone's shifts on some of the days to come were changed by hand, or by
 * time off given or removed (ADR 0079): the first and the last of them, which
 * may be one day. Dispatched once the transaction commits.
 */
final class DaysChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Staff $staff,
        public readonly CarbonImmutable $firstDay,
        public readonly CarbonImmutable $lastDay,
        public readonly Staff $by,
    ) {}
}
