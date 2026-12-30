<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;

/**
 * Swapping shifts (ADR 0085): staff ask for their own shifts, but for
 * trainers, whose follow their Trainer hours, and owners, who change the
 * rota themselves. The colleague answers, then someone who manages them both
 * and isn't one of them.
 */
final class ShiftSwapPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function askToSwap(User $user, Shift $shift): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $shift->staff_id === $staff->id && ! in_array($staff->role, [StaffRole::Owner, StaffRole::Trainer], true);
    }

    /**
     * Agree, as the colleague asked, or as anyone with the role at the branch
     * when it is offered to everyone and nobody took it yet.
     */
    public function acceptSwap(User $user, ShiftSwap $swap): bool
    {
        $staff = $this->staffFor($user);

        if ($staff === null || $swap->colleague_staff_id !== null || ! $swap->is_for_everyone) {
            return $staff !== null && $swap->colleague_staff_id === $staff->id;
        }

        return $swap->staff_id !== $staff->id
            && $swap->staff?->role === $staff->role
            && in_array($swap->branch_id, $staff->branchesWorkedAt()->modelKeys(), true);
    }

    /**
     * Not agree, or no longer.
     */
    public function declineSwap(User $user, ShiftSwap $swap): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $swap->colleague_staff_id === $staff->id;
    }

    public function withdrawSwap(User $user, ShiftSwap $swap): bool
    {
        return $this->staffFor($user)?->id === $swap->staff_id;
    }

    public function approveSwap(User $user, ShiftSwap $swap): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->manages($staff, $swap->staff) && $this->manages($staff, $swap->colleague);
    }

    private function manages(Staff $staff, ?Staff $person): bool
    {
        return $person !== null
            && $person->organization_id === $staff->organization_id
            && ! $person->is($staff)
            && $person->role->isManagedBy($staff->role)
            && $staff->covers($person);
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
