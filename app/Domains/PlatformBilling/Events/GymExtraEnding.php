<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Events;

use App\Domains\PlatformBilling\Models\GymExtra;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An extra the platform gave a gym ends in a few days, or an admin ended it
 * early (ADR 0083).
 */
final class GymExtraEnding implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly GymExtra $extra) {}
}
