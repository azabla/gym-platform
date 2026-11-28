<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Repeating expenses follow expenses (ADR 0047): owners and accountants see
 * and set every one, managers their branches'.
 */
final class RepeatingExpensePolicy
{
    private const ROLES_THAT_SPEND = [StaffRole::Owner, StaffRole::Accountant, StaffRole::Manager];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->spends($this->staffFor($user));
    }

    public function create(User $user): bool
    {
        return $this->spends($this->staffFor($user));
    }

    public function update(User $user, RepeatingExpense $repeating): bool
    {
        $staff = $this->staffFor($user);

        return $this->spends($staff) && $staff !== null && $repeating->organization_id === $staff->organization_id
            && RepeatingExpense::query()->seenBy($staff)->whereKey($repeating->getKey())->exists();
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }

    private function spends(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, self::ROLES_THAT_SPEND, true);
    }
}
