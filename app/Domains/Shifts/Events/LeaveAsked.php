<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Events;

use App\Domains\Shifts\Models\LeaveRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone asked for time off, and waits for an answer (ADR 0085). Dispatched
 * once the transaction commits.
 */
final class LeaveAsked implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly LeaveRequest $request) {}
}
