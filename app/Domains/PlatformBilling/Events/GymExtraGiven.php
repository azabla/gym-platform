<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Events;

use App\Domains\PlatformBilling\Models\GymExtra;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The platform gave a gym an extra on top of its plan (ADR 0083).
 */
final class GymExtraGiven implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly GymExtra $extra) {}
}
