<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPack;

/**
 * Who may do what with members' training packs (ADR 0052). Every staff member
 * sees them, but a trainer only the packs they train. Those who sell
 * memberships sell training and book its sessions, as does its trainer;
 * owners and managers cancel it.
 */
final class TrainingPackPolicy
{
    private const ROLES_THAT_SELL = [
        StaffRole::Owner,
        StaffRole::Manager,
        StaffRole::Receptionist,
    ];

    private const OWNERS_AND_MANAGERS = [
        StaffRole::Owner,
        StaffRole::Manager,
    ];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, TrainingPack $pack): bool
    {
        $staff = $this->staffFor($user, $pack);

        return $staff !== null && ($staff->role !== StaffRole::Trainer || $pack->trainer_staff_id === $staff->id);
    }

    public function create(User $user): bool
    {
        return $this->hasRole($this->staffFor($user), self::ROLES_THAT_SELL);
    }

    /**
     * Book a session on the pack: those at the desk, and its own trainer.
     */
    public function book(User $user, TrainingPack $pack): bool
    {
        $staff = $this->staffFor($user, $pack);

        return $this->hasRole($staff, self::ROLES_THAT_SELL)
            || ($staff?->role === StaffRole::Trainer && $staff->id === $pack->trainer_staff_id);
    }

    public function cancel(User $user, TrainingPack $pack): bool
    {
        return $this->hasRole($this->staffFor($user, $pack), self::OWNERS_AND_MANAGERS);
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the pack, when given, was sold at a branch of theirs in that gym).
     */
    private function staffFor(User $user, ?TrainingPack $pack = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($pack !== null && ($pack->organization_id !== $staff->organization_id || ! $staff->worksAtEach([$pack->branch_id]))) {
            return null;
        }

        return $staff;
    }

    /**
     * @param  list<StaffRole>  $roles
     */
    private function hasRole(?Staff $staff, array $roles): bool
    {
        return $staff !== null && in_array($staff->role, $roles, true);
    }
}
