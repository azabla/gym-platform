<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\ShopSale;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners, managers and receptionists sell at the desk shop at their
 * branches; accountants see the sales; owners and managers void one, with
 * a reason (ADR 0073).
 */
final class ShopSalePolicy
{
    private const ROLES_THAT_SELL = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    private const ROLES_THAT_SEE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist, StaffRole::Accountant];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SEE);
    }

    public function view(User $user, ShopSale $sale): bool
    {
        $staff = $this->staffFor($user);

        return $this->hasRole($staff, self::ROLES_THAT_SEE) && $staff !== null
            && $sale->organization_id === $staff->organization_id
            && $staff->worksAtEach([$sale->branch_id]);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SELL);
    }

    public function void(User $user, ShopSale $sale): bool
    {
        return $this->view($user, $sale) && $sale->voided_at === null && $this->hasRole($this->staffFor($user), [StaffRole::Owner, StaffRole::Manager]);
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
