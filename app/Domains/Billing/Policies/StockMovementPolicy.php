<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Stock at the desk (ADR 0073): those who sell (owners, managers,
 * receptionists) and accountants see it at their branches; those who sell
 * receive deliveries; owners and managers count it. Which branch is checked
 * when the change is made.
 */
final class StockMovementPolicy
{
    private const ROLES_THAT_SEE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist, StaffRole::Accountant];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SEE);
    }

    public function receive(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist]);
    }

    public function count(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), [StaffRole::Owner, StaffRole::Manager]);
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }

    /**
     * @param  list<StaffRole>  $roles
     */
    private function hasRole(?Staff $staff, array $roles): bool
    {
        return $staff !== null && in_array($staff->role, $roles, true);
    }
}
