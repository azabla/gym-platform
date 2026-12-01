<?php

declare(strict_types=1);

namespace App\Domains\Classes\Events;

use App\Domains\Classes\Models\GroupClass;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Classes were left without their trainer, who is off (ADR 0056): their
 * branches' managers put someone else on. Dispatched once the transaction
 * commits.
 */
final class GroupClassesNeedATrainer implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  Collection<int, GroupClass>  $classes
     */
    public function __construct(
        public readonly Collection $classes,
        public readonly int $trainerStaffId,
    ) {}
}
