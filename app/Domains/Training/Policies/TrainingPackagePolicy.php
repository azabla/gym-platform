<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPackage;

/**
 * Every staff member of a gym may see its training packages. Owners and
 * managers may also create, change (including the price) and archive them,
 * as with plans. See ADR 0052.
 */
final class TrainingPackagePolicy
{
    private const ROLES_THAT_MANAGE_PACKAGES = [
        StaffRole::Owner,
        StaffRole::Manager,
    ];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, TrainingPackage $package): bool
    {
        return $this->staffFor($user, $package) !== null;
    }

    public function create(User $user): bool
    {
        return $this->managesPackages($this->staffFor($user));
    }

    public function update(User $user, TrainingPackage $package): bool
    {
        return $this->managesThePackage($this->staffFor($user, $package), $package);
    }

    public function delete(User $user, TrainingPackage $package): bool
    {
        return $this->managesThePackage($this->staffFor($user, $package), $package);
    }

    /**
     * Owners and managers manage a package sold only at branches they work at:
     * a manager limited to some branches can't change a package sold at others.
     * See ADR 0023.
     */
    private function managesThePackage(?Staff $staff, TrainingPackage $package): bool
    {
        return $this->managesPackages($staff) && $staff?->worksAtEach($package->limitedToBranchIds()) === true;
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the package, when given, belongs to that gym).
     */
    private function staffFor(User $user, ?TrainingPackage $package = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($package !== null && $package->organization_id !== $staff->organization_id) {
            return null;
        }

        return $staff;
    }

    private function managesPackages(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, self::ROLES_THAT_MANAGE_PACKAGES, true);
    }
}
