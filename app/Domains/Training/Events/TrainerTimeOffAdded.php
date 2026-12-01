<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Training\Models\TrainerTimeOff;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A trainer has time off (ADR 0054): their classes on those days are left
 * without them (ADR 0056). Dispatched once the transaction commits.
 */
final class TrainerTimeOffAdded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly TrainerTimeOff $timeOff) {}
}
