<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Events;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Models\MonthPay;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone's month of pay, marked paid by mistake, waits to be paid again (ADR
 * 0080). Dispatched once the transaction commits.
 */
final class StaffPaymentUndone implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly MonthPay $pay,
        public readonly Staff $by,
    ) {}
}
