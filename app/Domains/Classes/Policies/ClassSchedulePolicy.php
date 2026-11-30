<?php

declare(strict_types=1);

namespace App\Domains\Classes\Policies;

use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * The weekly class timetable (ADR 0055): every staff member sees it; owners
 * and managers add slots and take them off, a manager only at their branches.
 */
final class ClassSchedulePolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function create(User $user): bool
    {
        return $this->manages($this->staffFor($user));
    }

    public function stop(User $user, ClassSchedule $schedule): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->manages($staff) && $schedule->organization_id === $staff->organization_id && $staff->worksAtEach([$schedule->branch_id]);
    }

    private function manages(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
