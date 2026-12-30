<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * People's leave (ADR 0085), which can be about their health: each sees
 * their own, owners everyone's, and managers that of the staff they manage.
 * Nobody sets their own days but an owner.
 */
final class LeavePolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function seeLeave(User $user): bool
    {
        return $this->staffFor($user)?->role->managesStaff() ?? false;
    }

    public function seeLeaveOf(User $user, Staff $person): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && ($person->is($staff) || $this->manages($staff, $person));
    }

    /**
     * Set the days the person has.
     */
    public function setLeaveOf(User $user, Staff $person): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->manages($staff, $person);
    }

    private function manages(Staff $staff, Staff $person): bool
    {
        return $person->organization_id === $staff->organization_id
            && ($staff->role === StaffRole::Owner || $person->role->isManagedBy($staff->role))
            && $staff->covers($person);
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
