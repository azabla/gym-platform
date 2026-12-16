<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\CashHandover;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Whoever closes a cash count hands cash over from their drawer (ADR 0070).
 * Owners and accountants see every handover, managers their branches', and
 * everyone the ones they gave or were given. The giver, an owner or a
 * manager cancels one; only the person it was handed to confirms it.
 */
final class CashHandoverPolicy
{
    private const ROLES_WITH_A_DRAWER = [StaffRole::Owner, StaffRole::Manager, StaffRole::Accountant, StaffRole::Receptionist];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasADrawer($this->staffFor($user));
    }

    public function view(User $user, CashHandover $handover): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $handover->organization_id === $staff->organization_id
            && CashHandover::query()->seenBy($staff)->whereKey($handover->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $this->hasADrawer($this->staffFor($user));
    }

    public function confirm(User $user, CashHandover $handover): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $handover->to_staff_id === $staff->getKey();
    }

    public function cancel(User $user, CashHandover $handover): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->view($user, $handover)
            && ($handover->staff_id === $staff->getKey() || in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true));
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }

    private function hasADrawer(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, self::ROLES_WITH_A_DRAWER, true);
    }
}
