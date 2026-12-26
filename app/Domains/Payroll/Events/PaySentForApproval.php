<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Events;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Models\MonthPay;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone's month of pay was sent to the owners to approve (ADR 0080), and
 * whether others of that month were waiting for them already. Dispatched once
 * the transaction commits.
 */
final class PaySentForApproval implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly MonthPay $pay,
        public readonly bool $othersWaiting,
        public readonly Staff $by,
    ) {}
}
