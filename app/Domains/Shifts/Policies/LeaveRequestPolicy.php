<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\LeaveRequest;

/**
 * Time off staff ask for (ADR 0085): everyone but owners asks, and owners
 * and the managers who manage them answer. Nobody answers their own.
 */
final class LeaveRequestPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function askForLeave(User $user): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $staff->role !== StaffRole::Owner;
    }

    public function answerLeave(User $user, LeaveRequest $request): bool
    {
        $staff = $this->staffFor($user);
        $person = $request->staff;

        return $staff !== null && $person !== null
            && $person->organization_id === $staff->organization_id
            && ! $person->is($staff)
            && $person->role->isManagedBy($staff->role)
            && $staff->covers($person);
    }

    public function withdrawLeave(User $user, LeaveRequest $request): bool
    {
        return $this->staffFor($user)?->id === $request->staff_id;
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
