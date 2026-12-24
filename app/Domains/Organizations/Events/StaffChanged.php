<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Events;

use App\Domains\Organizations\Models\Staff;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A staff member was added, given another role or other branches, archived or
 * restored. Dispatched once the transaction commits.
 */
final class StaffChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Staff $staff) {}
}
