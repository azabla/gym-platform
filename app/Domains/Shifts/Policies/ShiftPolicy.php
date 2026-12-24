<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * The rota and the hours worked (ADR 0079). Owners, managers and accountants
 * see everyone's at their branches, and who was late; everyone sees their
 * own. Owners change anyone's; managers their own and those of the staff they
 * manage (ADR 0019), but never what has passed of their own.
 */
final class ShiftPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return in_array($this->staffFor($user)?->role, [StaffRole::Owner, StaffRole::Manager, StaffRole::Accountant], true);
    }

    public function viewOwn(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    /**
     * Set the person's week, the days to come and their time off.
     */
    public function manage(User $user, Staff $person): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null
            && $person->organization_id === $staff->organization_id
            && ($person->is($staff) ? $staff->role->managesStaff() : $person->role->isManagedBy($staff->role))
            && $staff->covers($person);
    }

    /**
     * Change what counts of the person's hours gone by: a shift they missed,
     * days off given afterwards, and when they came and went.
     */
    public function correct(User $user, Staff $person): bool
    {
        $staff = $this->staffFor($user);

        return $this->manage($user, $person) && ($staff?->role === StaffRole::Owner || ! $person->is($staff));
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
