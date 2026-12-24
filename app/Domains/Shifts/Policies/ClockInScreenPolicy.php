<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockInScreen;

/**
 * The screens that show the clock-in code (ADR 0079): owners and managers set
 * them up at their branches, see them and remove them.
 */
final class ClockInScreenPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) && $staff->role->managesStaff();
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, ClockInScreen $screen): bool
    {
        return $this->viewAny($user) && $this->currentStaff->get()->worksAtEach([$screen->branch_id]);
    }
}
