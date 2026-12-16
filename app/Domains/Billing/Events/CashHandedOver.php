<?php

declare(strict_types=1);

namespace App\Domains\Billing\Events;

use App\Domains\Billing\Models\CashHandover;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Cash was handed to a person, who is to confirm it (ADR 0070).
 */
final class CashHandedOver implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly CashHandover $handover) {}
}
