<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingSession;

/**
 * Who may see and run training sessions (ADR 0052). Every staff member sees
 * them, a trainer only their own. Owners, managers and receptionists book,
 * mark and cancel any session; a trainer those of the training they give.
 * Accountants look, never book.
 */
final class TrainingSessionPolicy
{
    private const ROLES_THAT_RUN_THE_DESK = [
        StaffRole::Owner,
        StaffRole::Manager,
        StaffRole::Receptionist,
    ];

    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    public function view(User $user, TrainingSession $session): bool
    {
        $staff = $this->staffFor($user, $session->organization_id);

        return $staff !== null && ($staff->role !== StaffRole::Trainer || $session->trainer_staff_id === $staff->id);
    }

    /**
     * Book sessions at all: those at the desk, and trainers.
     */
    public function create(User $user): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && ($staff->role === StaffRole::Trainer || in_array($staff->role, self::ROLES_THAT_RUN_THE_DESK, true));
    }

    /**
     * Mark, cancel, confirm or decline the session.
     */
    public function update(User $user, TrainingSession $session): bool
    {
        return $this->runs($this->staffFor($user, $session->organization_id), $session->trainer_staff_id);
    }

    private function runs(?Staff $staff, int $trainerStaffId): bool
    {
        return $staff !== null && (in_array($staff->role, self::ROLES_THAT_RUN_THE_DESK, true)
            || ($staff->role === StaffRole::Trainer && $staff->id === $trainerStaffId));
    }

    /**
     * The user's staff record in the current gym, if they are acting there
     * (and the record, when given, belongs to that gym).
     */
    private function staffFor(User $user, ?int $organizationId = null): ?Staff
    {
        $staff = $this->currentStaff->get();

        if (! $staff->user()->is($user)) {
            return null;
        }

        if ($organizationId !== null && $organizationId !== $staff->organization_id) {
            return null;
        }

        return $staff;
    }
}
