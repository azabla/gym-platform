<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Events;

use App\Domains\Organizations\Models\Staff;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone's usual week was changed (ADR 0079), and with it their shifts to
 * come. Dispatched once the transaction commits.
 */
final class WeekSet implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Staff $staff, public readonly Staff $by) {}
}
