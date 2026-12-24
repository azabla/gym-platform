<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockIn;

/**
 * When staff came and went (ADR 0079): whoever sees the rota sees it and
 * downloads the hours; an owner or manager records and corrects it for the
 * staff they manage, at their branches, a manager never for themselves.
 */
final class ClockInPolicy
{
    public function __construct(private CurrentStaff $currentStaff, private ShiftPolicy $shifts) {}

    public function viewAny(User $user): bool
    {
        return $this->shifts->viewAny($user);
    }

    public function view(User $user, ClockIn $clockIn): bool
    {
        return $this->viewAny($user) && $this->currentStaff->get()->worksAtEach([$clockIn->branch_id]);
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Record times by hand, for someone they may correct.
     */
    public function create(User $user): bool
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) && $staff->role->managesStaff();
    }

    public function correct(User $user, ClockIn $clockIn): bool
    {
        $person = $clockIn->staff;

        return $person instanceof Staff && $this->view($user, $clockIn) && $this->shifts->correct($user, $person);
    }
}
