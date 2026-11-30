<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainerTimeOff;

/**
 * Trainers' time off (ADR 0054): a trainer adds and removes their own; owners
 * and managers anyone's, a manager only for a trainer at their branches.
 * Every staff member sees it.
 */
final class TrainerTimeOffPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    /**
     * Give the trainer time off.
     */
    public function addFor(User $user, Staff $trainer): bool
    {
        return $this->manages($this->staffFor($user), $trainer);
    }

    public function delete(User $user, TrainerTimeOff $timeOff): bool
    {
        $trainer = $timeOff->trainer;

        return $trainer !== null && $this->manages($this->staffFor($user), $trainer);
    }

    private function manages(?Staff $staff, Staff $trainer): bool
    {
        if ($staff === null || $trainer->organization_id !== $staff->organization_id) {
            return false;
        }

        return $staff->id === $trainer->id
            || (in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true) && $staff->worksAtEach($trainer->limitedToBranchIds()));
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
