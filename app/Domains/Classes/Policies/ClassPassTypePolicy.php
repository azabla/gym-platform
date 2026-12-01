<?php

declare(strict_types=1);

namespace App\Domains\Classes\Policies;

use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Every staff member of a gym may see its class pass types. Owners and
 * managers may also create, change (including the price) and archive them,
 * as with training packages. See ADR 0057.
 */
final class ClassPassTypePolicy
{
    private const ROLES_THAT_MANAGE_PASS_TYPES = [
        StaffRole::Owner,
        StaffRole::Manager,
    ];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, ClassPassType $passType): bool
    {
        return $this->staffFor($user, $passType) !== null;
    }

    public function create(User $user): bool
    {
        return $this->managesPassTypes($this->staffFor($user));
    }

    public function update(User $user, ClassPassType $passType): bool
    {
        return $this->managesThePassType($this->staffFor($user, $passType), $passType);
    }

    public function delete(User $user, ClassPassType $passType): bool
    {
        return $this->managesThePassType($this->staffFor($user, $passType), $passType);
    }

    /**
     * Owners and managers manage a pass type sold only at branches they work at:
     * a manager limited to some branches can't change a pass type sold at others.
     * See ADR 0023.
     */
    private function managesThePassType(?Staff $staff, ClassPassType $passType): bool
    {
        return $this->managesPassTypes($staff) && $staff?->worksAtEach($passType->limitedToBranchIds()) === true;
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the pass type, when given, belongs to that gym).
     */
    private function staffFor(User $user, ?ClassPassType $passType = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($passType !== null && $passType->organization_id !== $staff->organization_id) {
            return null;
        }

        return $staff;
    }

    private function managesPassTypes(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, self::ROLES_THAT_MANAGE_PASS_TYPES, true);
    }
}
