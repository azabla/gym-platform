<?php

declare(strict_types=1);

namespace App\Domains\Classes\Policies;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Who may do what with members' class passes (ADR 0057): those who sell
 * memberships and training see and sell them, at their branches; owners and
 * managers cancel them. Trainers don't see passes, which are money.
 */
final class ClassPassPolicy
{
    private const ROLES_THAT_SELL = [
        StaffRole::Owner,
        StaffRole::Manager,
        StaffRole::Receptionist,
        StaffRole::Accountant,
    ];

    private const ROLES_THAT_SELL_AT_THE_DESK = [
        StaffRole::Owner,
        StaffRole::Manager,
        StaffRole::Receptionist,
    ];

    private const OWNERS_AND_MANAGERS = [
        StaffRole::Owner,
        StaffRole::Manager,
    ];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SELL);
    }

    public function view(User $user, ClassPass $pass): bool
    {
        return $this->hasRole($this->staffFor($user, $pass), self::ROLES_THAT_SELL);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SELL_AT_THE_DESK);
    }

    public function cancel(User $user, ClassPass $pass): bool
    {
        return $this->hasRole($this->staffFor($user, $pass), self::OWNERS_AND_MANAGERS);
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the pass, when given, was sold at a branch of theirs in that gym).
     */
    private function staffFor(User $user, ?ClassPass $pass = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($pass !== null && ($pass->organization_id !== $staff->organization_id || ! $staff->worksAtEach([$pass->branch_id]))) {
            return null;
        }

        return $staff;
    }

    /**
     * @param  list<StaffRole>  $roles
     */
    private function hasRole(?Staff $staff, array $roles): bool
    {
        return $staff !== null && in_array($staff->role, $roles, true);
    }
}
