<?php

declare(strict_types=1);

namespace App\Domains\Billing\Policies;

use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners, managers and receptionists agree parts, as they sell, and
 * accountants see them (ADR 0077). Receptionists stay within the gym's
 * limits, which PaymentAgreement checks; only owners and managers end one.
 */
final class PaymentAgreementPolicy
{
    private const ROLES_THAT_AGREE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist];

    private const ROLES_THAT_SEE = [StaffRole::Owner, StaffRole::Manager, StaffRole::Receptionist, StaffRole::Accountant];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SEE);
    }

    public function view(User $user, PaymentAgreement $agreement): bool
    {
        $staff = $this->staffFor($user);

        return $this->hasRole($staff, self::ROLES_THAT_SEE) && $staff !== null
            && $agreement->organization_id === $staff->organization_id
            && $staff->worksAtEach([$agreement->branchId()]);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_AGREE);
    }

    public function end(User $user, PaymentAgreement $agreement): bool
    {
        return $this->view($user, $agreement) && $this->hasRole($this->staffFor($user), PaymentAgreement::ROLES_PAST_THE_LIMITS);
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
