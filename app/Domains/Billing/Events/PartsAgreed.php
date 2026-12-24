<?php

declare(strict_types=1);

namespace App\Domains\Billing\Events;

use App\Domains\Billing\Models\PaymentAgreement;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A member and the desk agreed to pay a sale in parts (ADR 0077), and the
 * member is told.
 */
final class PartsAgreed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PaymentAgreement $agreement) {}
}
