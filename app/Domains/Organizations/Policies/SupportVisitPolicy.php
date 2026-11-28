<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * A gym's owners see every time the platform's admins opened its panel to
 * help (ADR 0048). Nobody in a gym changes them.
 */
final class SupportVisitPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) && $staff->role === StaffRole::Owner;
    }
}
