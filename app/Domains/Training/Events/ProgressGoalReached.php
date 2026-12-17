<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Training\Models\ProgressGoal;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A measurement reached the member's goal. Dispatched once the transaction commits (ADR 0074).
 */
final class ProgressGoalReached implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ProgressGoal $goal) {}
}
