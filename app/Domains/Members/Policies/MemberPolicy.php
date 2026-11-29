<?php

declare(strict_types=1);

namespace App\Domains\Members\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Every staff member of a gym may look its members up. Owners, managers and
 * receptionists may also register, edit and archive them. See ADR 0005.
 */
final class MemberPolicy
{
    private const ROLES_THAT_MANAGE_MEMBERS = [
        StaffRole::Owner,
        StaffRole::Manager,
        StaffRole::Receptionist,
    ];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    /**
     * Download the members report, with every member's phone number and
     * balance: owners and managers only (ADR 0024).
     */
    public function export(User $user): bool
    {
        return in_array($this->staffFor($user)?->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    /**
     * Download a copy of everything the gym holds about the member, for them
     * (ADR 0049): owners, and managers for members at their branches.
     */
    public function downloadData(User $user, Member $member): bool
    {
        $staff = $this->staffFor($user, $member);

        if ($staff === null || ! in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true)) {
            return false;
        }

        $branchIds = $staff->limitedToBranchIds();

        return $branchIds === null || in_array($member->home_branch_id, $branchIds, true);
    }

    /**
     * Ask for the member to be erased, or undo it: owners only (ADR 0049).
     */
    public function erase(User $user, Member $member): bool
    {
        return $this->staffFor($user, $member)?->role === StaffRole::Owner;
    }

    public function view(User $user, Member $member): bool
    {
        return $this->staffFor($user, $member) !== null;
    }

    public function create(User $user): bool
    {
        return $this->managesMembers($this->staffFor($user));
    }

    public function update(User $user, Member $member): bool
    {
        return $this->managesMembers($this->staffFor($user, $member));
    }

    public function delete(User $user, Member $member): bool
    {
        return $this->managesMembers($this->staffFor($user, $member));
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the member, when given, belongs to that gym).
     */
    private function staffFor(User $user, ?Member $member = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($member !== null && $member->organization_id !== $staff->organization_id) {
            return null;
        }

        return $staff;
    }

    private function managesMembers(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, self::ROLES_THAT_MANAGE_MEMBERS, true);
    }
}
