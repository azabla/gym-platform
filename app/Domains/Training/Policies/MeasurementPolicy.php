<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\TrainingPack;

/**
 * Who may see and record a member's progress (ADR 0074), which is health
 * data: owners; managers for members whose home branch is theirs; and
 * trainers for members they train (a training pack with them, not
 * cancelled). Receptionists and accountants don't. Members see and record
 * their own in the app, outside staff policies.
 */
final class MeasurementPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    /**
     * See the member's measurements and goals.
     */
    public function track(User $user, Member $member): bool
    {
        $staff = $this->staffFor($user);

        if ($staff === null || $member->organization_id !== $staff->organization_id) {
            return false;
        }

        return match ($staff->role) {
            StaffRole::Owner => true,
            StaffRole::Manager => $staff->limitedToBranchIds() === null || in_array($member->home_branch_id, (array) $staff->limitedToBranchIds(), true),
            StaffRole::Trainer => TrainingPack::query()
                ->where('member_id', $member->id)
                ->where('trainer_staff_id', $staff->id)
                ->whereNull('cancelled_at')
                ->exists(),
            default => false,
        };
    }

    /**
     * Record the member's measurements and set their goals: whoever sees them.
     */
    public function record(User $user, Member $member): bool
    {
        return $this->track($user, $member);
    }

    /**
     * Delete an entry: owners and managers who may track the member, or the
     * staff member who recorded it.
     */
    public function delete(User $user, Measurement $measurement): bool
    {
        $staff = $this->staffFor($user);

        if ($staff === null || ! $this->track($user, $measurement->member)) {
            return false;
        }

        return in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true) || $measurement->recorded_by_staff_id === $staff->id;
    }

    private function staffFor(User $user): ?Staff
    {
        if (! $this->currentStaff->has()) {
            return null;
        }

        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
