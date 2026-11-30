<?php

declare(strict_types=1);

namespace App\Domains\Classes\Policies;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Classes on the timetable (ADR 0055): every staff member sees them at their
 * branches, a trainer only those they teach. Owners and managers add,
 * change and cancel classes; those at the desk and the class's trainer book
 * members and take attendance.
 */
final class GroupClassPolicy
{
    private const ROLES_AT_THE_DESK = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, GroupClass $groupClass): bool
    {
        $staff = $this->staffFor($user, $groupClass);

        return $staff !== null && ($staff->role !== StaffRole::Trainer || $groupClass->trainer_staff_id === $staff->id);
    }

    public function create(User $user): bool
    {
        return in_array($this->staffFor($user)?->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    /**
     * Change or cancel the class.
     */
    public function update(User $user, GroupClass $groupClass): bool
    {
        return in_array($this->staffFor($user, $groupClass)?->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    /**
     * Book members on the class and take its attendance.
     */
    public function run(User $user, GroupClass $groupClass): bool
    {
        $staff = $this->staffFor($user, $groupClass);

        return $staff !== null && (in_array($staff->role, self::ROLES_AT_THE_DESK, true) || $groupClass->trainer_staff_id === $staff->id);
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the class, when given, is at a branch of theirs in that gym).
     */
    private function staffFor(User $user, ?GroupClass $groupClass = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($groupClass !== null && ($groupClass->organization_id !== $staff->organization_id || ! $staff->worksAtEach([$groupClass->branch_id]))) {
            return null;
        }

        return $staff;
    }
}
