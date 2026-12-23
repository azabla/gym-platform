<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners, managers and receptionists work with leads (ADR 0075): owners
 * and staff at every branch with all of them, the others with those at
 * their branches and those with no branch. Trainers and accountants don't.
 * Only owners erase a lead at once.
 */
final class LeadPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, Lead $lead): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null
            && $lead->organization_id === $staff->organization_id
            && ($lead->branch_id === null || $staff->worksAtEach([$lead->branch_id]));
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Log notes, follow up, assign, start a trial, lose and reopen.
     */
    public function update(User $user, Lead $lead): bool
    {
        return $this->view($user, $lead);
    }

    /**
     * Download the leads as a CSV: owners and managers, as with members.
     */
    public function export(User $user): bool
    {
        return in_array($this->staffFor($user)?->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    public function delete(User $user, Lead $lead): bool
    {
        return $this->view($user, $lead) && $this->staffFor($user)?->role === StaffRole::Owner;
    }

    private function staffFor(User $user): ?Staff
    {
        if (! $this->currentStaff->has()) {
            return null;
        }

        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) && in_array($staff->role, Lead::ROLES, true) ? $staff : null;
    }
}
