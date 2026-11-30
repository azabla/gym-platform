<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Training\Models\TrainingSession;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Staff booked a session, or confirmed one the member asked for. Dispatched once the transaction commits (ADR 0052).
 */
final class TrainingSessionBooked implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly TrainingSession $session) {}
}
