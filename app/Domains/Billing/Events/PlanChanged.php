<?php

declare(strict_types=1);

namespace App\Domains\Billing\Events;

use App\Domains\Memberships\Models\Membership;
use App\Domains\Shared\Money\Money;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A member's plan was changed partway through (ADR 0078): from one
 * membership to another, with the credit that came off the new one's price,
 * and how many booked classes the new plan doesn't include. The member is
 * told, and a visit they made that day counts on the new plan.
 */
final class PlanChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Membership $from,
        public readonly Membership $to,
        public readonly Money $credit,
        public readonly int $classesCancelled,
    ) {}
}
