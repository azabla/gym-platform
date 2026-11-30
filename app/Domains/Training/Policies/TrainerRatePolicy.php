<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Trainer pay (ADR 0052): the roles that see the gym's money see what
 * trainers earn and download the report; owners and managers set the rates.
 * A trainer sees only their own earnings, on My earnings.
 */
final class TrainerRatePolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user)?->role->seesMoney() === true;
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return in_array($this->staffFor($user)?->role, [StaffRole::Owner, StaffRole::Manager], true);
    }

    /**
     * See their own earnings: trainers.
     */
    public function viewOwn(User $user): bool
    {
        return $this->staffFor($user)?->role === StaffRole::Trainer;
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
