<?php

declare(strict_types=1);

namespace App\Domains\Classes\Events;

use App\Domains\Classes\Models\ClassBooking;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A place in a class was marked came or no-show, which may use a visit of
 * the member's visit pack (ADR 0063).
 */
final class ClassPlaceMarked implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ClassBooking $booking) {}
}
