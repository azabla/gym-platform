<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Models\MonthPay;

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
     * Open My pay, with their own paid months.
     */
    public function seeOwnPay(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    /**
     * Read or print a payslip: their own once it is paid, and one of someone
     * whose pay they see once it is approved.
     */
    public function seePayslip(User $user, MonthPay $pay): bool
    {
        $isTheirs = $pay->staff_id === $this->staffFor($user)?->id;

        return ($isTheirs && $pay->paid_at !== null) || ($pay->approved_at !== null && $this->seePayOf($user, $pay->staff));
    }

    /**
     * Mark the person's approved pay as paid.
     */
    public function payPerson(User $user, Staff $person): bool
    {
        return $this->seePayOf($user, $person);
    }

    /**
     * Record the month's income tax and pension as paid over, which is
     * everyone's.
     */
    public function payAuthorities(User $user): bool
    {
        return $this->seePay($user) && $this->staffFor($user)?->works_at_all_branches === true;
    }

    /**
     * Approve months of pay and send them back, give advances, and undo what
     * was recorded as paid.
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
