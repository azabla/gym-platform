<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\Charge;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners keep the price list of charges for invoices (ADR 0071); those who
 * raise invoices or take their payments (owners, managers, receptionists,
 * accountants) read it.
 */
final class ChargePolicy
{
    private const ROLES_THAT_READ = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist, StaffRole::Accountant];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_READ);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), [StaffRole::Owner]);
    }

    public function update(User $user, Charge $charge): bool
    {
        $staff = $this->staffFor($user);

        return $this->hasRole($staff, [StaffRole::Owner]) && $staff !== null && $charge->organization_id === $staff->organization_id;
    }

    public function delete(User $user, Charge $charge): bool
    {
        return $this->update($user, $charge);
    }

    public function restore(User $user, Charge $charge): bool
    {
        return $this->update($user, $charge);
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
