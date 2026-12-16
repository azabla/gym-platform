<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Those who raise invoices (owners, managers, receptionists) set up,
 * change and stop repeating ones at their branches; accountants see them
 * (ADR 0072).
 */
final class RepeatingInvoicePolicy
{
    private const ROLES_THAT_RAISE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    private const ROLES_THAT_SEE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist, StaffRole::Accountant];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SEE);
    }

    public function view(User $user, RepeatingInvoice $repeating): bool
    {
        $staff = $this->staffFor($user);

        return $this->hasRole($staff, self::ROLES_THAT_SEE) && $staff !== null
            && $repeating->organization_id === $staff->organization_id
            && $staff->worksAtEach([$repeating->branch_id]);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_RAISE);
    }

    public function update(User $user, RepeatingInvoice $repeating): bool
    {
        return $this->view($user, $repeating) && $this->hasRole($this->staffFor($user), self::ROLES_THAT_RAISE);
    }

    public function stop(User $user, RepeatingInvoice $repeating): bool
    {
        return $this->update($user, $repeating) && $repeating->stopped_at === null;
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
