<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Events;

use App\Domains\Memberships\Models\ScheduledOffer;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An offer for an audience wasn't given: the audience had grown past 500
 * members by the time it was due (ADR 0065).
 */
final class ScheduledOfferNotGiven implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ScheduledOffer $scheduledOffer) {}
}
