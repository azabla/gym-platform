<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Events;

use App\Domains\Organizations\Models\SupportVisit;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A platform admin opened a gym's staff panel to help it (ADR 0048), once the
 * transaction commits, so its owners can be told.
 */
final class SupportVisitStarted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly SupportVisit $visit) {}
}
