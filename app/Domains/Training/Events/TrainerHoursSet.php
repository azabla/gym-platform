<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Organizations\Models\Staff;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A trainer's week was set (ADR 0054), and with it their shifts (ADR 0079).
 * Dispatched once the transaction commits.
 */
final class TrainerHoursSet implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Staff $trainer) {}
}
