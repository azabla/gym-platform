<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Events;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Models\SalaryAdvance;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone was given an advance on their salary (ADR 0080). Dispatched once
 * the transaction commits.
 */
final class AdvanceGiven implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly SalaryAdvance $advance,
        public readonly Staff $by,
    ) {}
}
