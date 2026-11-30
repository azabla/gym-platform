<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Trainers' working hours (ADR 0054): every staff member sees them, so the
 * desk knows who is in; owners and managers set them, a manager only for a
 * trainer at their branches.
 */
final class TrainerHourPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    /**
     * Set the trainer's hours.
     */
    public function setFor(User $user, Staff $trainer): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null
            && in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true)
            && $trainer->organization_id === $staff->organization_id
            && $staff->worksAtEach($trainer->limitedToBranchIds());
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
