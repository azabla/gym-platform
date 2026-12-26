<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Events;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Models\MonthPay;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone's month of pay was marked paid (ADR 0080), which may come to
 * nothing once an advance is taken back. Dispatched once the transaction
 * commits.
 */
final class StaffPaid implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly MonthPay $pay,
        public readonly Staff $by,
    ) {}
}
