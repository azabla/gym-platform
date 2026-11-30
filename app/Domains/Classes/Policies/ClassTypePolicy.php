<?php

declare(strict_types=1);

namespace App\Domains\Classes\Policies;

use App\Domains\Classes\Models\ClassType;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Every staff member of a gym sees its class types; owners and managers add,
 * change and archive them (ADR 0055).
 */
final class ClassTypePolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, ClassType $classType): bool
    {
        return $this->staffFor($user, $classType) !== null;
    }

    public function create(User $user): bool
    {
        return $this->manages($this->staffFor($user));
    }

    public function update(User $user, ClassType $classType): bool
    {
        return $this->manages($this->staffFor($user, $classType));
    }

    public function delete(User $user, ClassType $classType): bool
    {
        return $this->manages($this->staffFor($user, $classType));
    }

    private function manages(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    private function staffFor(User $user, ?ClassType $classType = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user) || ($classType !== null && $classType->organization_id !== $staff->organization_id)) {
            return null;
        }

        return $staff;
    }
}
