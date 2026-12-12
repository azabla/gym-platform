<?php

declare(strict_types=1);

namespace App\Domains\Members\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners and managers, who give offers and speak to the gym, save
 * audiences and use any of the gym's (ADR 0065). Owners change and archive
 * every audience; a manager only those they saved.
 */
final class AudiencePolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->usesAudiences($this->staffFor($user));
    }

    public function view(User $user, Audience $audience): bool
    {
        $staff = $this->staffFor($user);

        return $this->usesAudiences($staff) && $staff !== null && $audience->organization_id === $staff->organization_id;
    }

    public function create(User $user): bool
    {
        return $this->usesAudiences($this->staffFor($user));
    }

    public function update(User $user, Audience $audience): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->view($user, $audience)
            && ($staff->role === StaffRole::Owner || $audience->created_by_staff_id === $staff->id);
    }

    public function delete(User $user, Audience $audience): bool
    {
        return $this->update($user, $audience);
    }

    public function restore(User $user, Audience $audience): bool
    {
        return $this->update($user, $audience);
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }

    private function usesAudiences(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true);
    }
}
