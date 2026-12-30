<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Events;

use App\Domains\Shifts\Models\LeaveRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Time off someone asked for was approved or refused (ADR 0085). Dispatched
 * once the transaction commits.
 */
final class LeaveAnswered implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly LeaveRequest $request) {}
}
