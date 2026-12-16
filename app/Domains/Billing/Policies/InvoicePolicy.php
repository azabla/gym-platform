<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners, managers and receptionists raise invoices at their branches, as
 * they sell; accountants see them and take their payments; owners and
 * managers cancel one, with a reason (ADR 0071).
 */
final class InvoicePolicy
{
    private const ROLES_THAT_RAISE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    private const ROLES_THAT_SEE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist, StaffRole::Accountant];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SEE);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        $staff = $this->staffFor($user);

        return $this->hasRole($staff, self::ROLES_THAT_SEE) && $staff !== null
            && $invoice->organization_id === $staff->organization_id
            && $staff->worksAtEach([$invoice->branch_id]);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_RAISE);
    }

    /**
     * Take a payment towards it, or send a payment link: whoever sees it.
     */
    public function pay(User $user, Invoice $invoice): bool
    {
        return $this->view($user, $invoice) && $invoice->cancelled_at === null;
    }

    public function cancel(User $user, Invoice $invoice): bool
    {
        $staff = $this->staffFor($user);

        return $this->view($user, $invoice) && $this->hasRole($staff, [StaffRole::Owner, StaffRole::Manager]);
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
