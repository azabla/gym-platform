<?php

declare(strict_types=1);

namespace App\Domains\Classes\Events;

use App\Domains\Classes\Models\ClassBooking;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A place freed up in a full class and went to the first member waiting,
 * who is told (ADR 0055). Dispatched once the transaction commits.
 */
final class ClassPlaceGiven implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ClassBooking $booking) {}
}
