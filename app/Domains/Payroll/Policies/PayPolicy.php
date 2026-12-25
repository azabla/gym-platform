<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Staff pay (ADR 0080). Owners see and set everyone's; accountants see that
 * of the people whose branches are all theirs, and set it for anyone among
 * them but owners and themselves. Managers never see it. The abilities have
 * names of their own, so a platform support visit is refused them (ADR 0048).
 */
final class PayPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    /**
     * See staff pay at all: the pages, the figures and the downloads.
     */
    public function seePay(User $user): bool
    {
        return in_array($this->staffFor($user)?->role, [StaffRole::Owner, StaffRole::Accountant], true);
    }

    public function seePayOf(User $user, Staff $person): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null
            && $this->seePay($user)
            && $person->organization_id === $staff->organization_id
            && $staff->covers($person);
    }

    /**
     * Set what the person is paid, and prepare their months.
     */
    public function setPay(User $user, Staff $person): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null
            && $this->seePayOf($user, $person)
            && ($staff->role === StaffRole::Owner || ($person->role !== StaffRole::Owner && ! $person->is($staff)));
    }

    /**
     * Approve months of pay, and send them back.
     */
    public function approvePay(User $user): bool
    {
        return $this->staffFor($user)?->role === StaffRole::Owner;
    }

    /**
     * Change how the gym works out pay: tax, pension and extra hours.
     */
    public function changePaySettings(User $user): bool
    {
        return $this->staffFor($user)?->role === StaffRole::Owner;
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
