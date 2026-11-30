<?php

declare(strict_types=1);

namespace App\Domains\Training\Events;

use App\Domains\Training\Models\TrainingPack;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A member bought training in the app, and it was created once Chapa
 * confirmed the payment, so their trainer hears of the new client (ADR 0053).
 * Dispatched once the transaction commits.
 */
final class TrainingBoughtInApp implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly TrainingPack $pack) {}
}
