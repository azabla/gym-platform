<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Training\Models\TrainingSession;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The member asked for a session in the app; it waits for the trainer to confirm or decline. Dispatched once the transaction commits (ADR 0052).
 */
final class TrainingSessionAsked implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly TrainingSession $session) {}
}
