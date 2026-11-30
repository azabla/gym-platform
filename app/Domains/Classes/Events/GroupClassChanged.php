<?php

declare(strict_types=1);

namespace App\Domains\Classes\Events;

use App\Domains\Classes\Models\GroupClass;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The gym moved a class or changed its trainer, so its booked members are told. Dispatched once the transaction commits (ADR 0055).
 */
final class GroupClassChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly GroupClass $groupClass) {}
}
