<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\Expense;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners and accountants record and see every expense; managers record and
 * see their branches'; trainers don't see expenses or profit. See ADR 0047.
 * Receptionists record only cash paid from their own drawer, see only
 * those, and void one only until it is counted (ADR 0068); they never see
 * profit or reports.
 */
final class ExpensePolicy
{
    private const ROLES_THAT_SPEND = [StaffRole::Owner, StaffRole::Accountant, StaffRole::Manager];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->spendsOrPaysFromTheDrawer($this->staffFor($user));
    }

    public function view(User $user, Expense $expense): bool
    {
        $staff = $this->staffFor($user);

        return $this->spendsOrPaysFromTheDrawer($staff) && $staff !== null && $expense->organization_id === $staff->organization_id && Expense::query()->seenBy($staff)->whereKey($expense->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $this->spendsOrPaysFromTheDrawer($this->staffFor($user));
    }

    /**
     * Download the expenses report and see profit.
     */
    public function export(User $user): bool
    {
        return $this->spends($this->staffFor($user));
    }

    public function void(User $user, Expense $expense): bool
    {
        $staff = $this->staffFor($user);

        if ($staff !== null && $staff->role === StaffRole::Receptionist) {
            return $this->view($user, $expense) && $expense->cash_count_id === null;
        }

        return $this->view($user, $expense);
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }

    private function spendsOrPaysFromTheDrawer(?Staff $staff): bool
    {
        return $this->spends($staff) || ($staff !== null && $staff->role === StaffRole::Receptionist);
    }

    private function spends(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, self::ROLES_THAT_SPEND, true);
    }
}
