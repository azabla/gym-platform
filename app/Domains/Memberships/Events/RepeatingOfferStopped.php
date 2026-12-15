<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Events;

use App\Domains\Memberships\Models\RepeatingOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A repeating offer stopped by itself, its audience archived (ADR 0066).
 */
final class RepeatingOfferStopped implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly RepeatingOffer $repeatingOffer) {}
}
