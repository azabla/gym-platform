<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Events;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayAccountNews;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A staff member's bank account was entered, confirmed, refused or removed
 * (ADR 0086). It carries only the last 4 digits. Dispatched once the
 * transaction commits.
 */
final class PayAccountChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  bool  $ownersKnow  whether one of theirs waited already, which the owners were told
     */
    public function __construct(
        public readonly Staff $person,
        public readonly PayAccountNews $news,
        public readonly string $lastFour,
        public readonly Staff $by,
        public readonly bool $ownersKnow = false,
    ) {}
}
