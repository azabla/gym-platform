<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Events;

use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Models\ShiftSwap;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A swap of shifts was asked for, or moved on to the status (ADR 0085);
 * $before is what it was, none when it is new. Dispatched once the
 * transaction commits.
 */
final class SwapMoved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly ShiftSwap $swap,
        public readonly SwapStatus $status,
        public readonly ?SwapStatus $before,
    ) {}
}
