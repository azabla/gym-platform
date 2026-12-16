<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\Product;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners keep the list of products sold at the desk (ADR 0073); those who
 * sell or look after stock (owners, managers, receptionists, accountants)
 * read it.
 */
final class ProductPolicy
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

    public function update(User $user, Product $product): bool
    {
        $staff = $this->staffFor($user);

        return $this->hasRole($staff, [StaffRole::Owner]) && $staff !== null && $product->organization_id === $staff->organization_id;
    }

    public function delete(User $user, Product $product): bool
    {
        return $this->update($user, $product);
    }

    public function restore(User $user, Product $product): bool
    {
        return $this->update($user, $product);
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
