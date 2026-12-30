<?php

declare(strict_types=1);

namespace App\Domains\Training\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainerTimeOff;
use Illuminate\Auth\Access\Response;

/**
 * Trainers' time off (ADR 0054): a trainer asks for their own (ADR 0085), or
 * adds and removes it at a gym without shifts; owners
 * and managers anyone's, a manager only for a trainer at their branches.
 * Every staff member sees it.
 */
final class TrainerTimeOffPolicy
{
    public function __construct(private CurrentStaff $currentStaff, private Packages $packages) {}

    public function viewAny(User $user): bool
    {
        return $this->staffFor($user) !== null;
    }

    /**
     * Give the trainer time off.
     */
    public function addFor(User $user, Staff $trainer): Response
    {
        return $this->changes($this->staffFor($user), $trainer);
    }

    public function delete(User $user, TrainerTimeOff $timeOff): Response
    {
        $trainer = $timeOff->trainer;

        return $trainer === null ? Response::deny() : $this->changes($this->staffFor($user), $trainer);
    }

    /**
     * See why the trainer is off, which can be about their health.
     */
    public function seeReason(User $user, TrainerTimeOff $timeOff): bool
    {
        $trainer = $timeOff->trainer;

        return $trainer !== null && $this->manages($this->staffFor($user), $trainer);
    }

    /**
     * A trainer changes their own only at a gym without shifts, where nobody
     * would answer if they asked (ADR 0085).
     */
    private function changes(?Staff $staff, Staff $trainer): Response
    {
        return match (true) {
            ! $this->manages($staff, $trainer) => Response::deny(),
            $staff?->id === $trainer->id && $this->packages->includes(Feature::Shifts) => Response::deny(__('Ask for time off, and an owner or manager approves it.')),
            default => Response::allow(),
        };
    }

    private function manages(?Staff $staff, Staff $trainer): bool
    {
        if ($staff === null || $trainer->organization_id !== $staff->organization_id) {
            return false;
        }

        return $staff->id === $trainer->id
            || (in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true) && $staff->worksAtEach($trainer->limitedToBranchIds()));
    }

    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }
}
