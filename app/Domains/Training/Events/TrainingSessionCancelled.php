<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Training\Models\TrainingSession;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A booked or asked-for session was cancelled: by the member in the app, or
 * by staff. Dispatched once the transaction commits (ADR 0052).
 */
final class TrainingSessionCancelled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly TrainingSession $session,
        public readonly bool $byTheMember,
    ) {}
}
