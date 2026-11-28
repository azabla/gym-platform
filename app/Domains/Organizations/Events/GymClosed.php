<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Events;

use App\Domains\Organizations\Models\Organization;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An admin closed the gym for good (ADR 0048), once the transaction commits,
 * so its owners can be told to download their data before it is erased.
 */
final class GymClosed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Organization $gym) {}
}
