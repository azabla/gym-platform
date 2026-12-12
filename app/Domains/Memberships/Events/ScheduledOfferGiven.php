<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Events;

use App\Domains\Memberships\Models\ScheduledOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An offer scheduled for later was given to its members (ADR 0064).
 */
final class ScheduledOfferGiven implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ScheduledOffer $scheduledOffer) {}
}
