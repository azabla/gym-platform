<?php

declare(strict_types=1);

namespace App\Domains\Announcements\Policies;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners and managers, who speak to the gym, make announcements repeat (ADR 0066).
 * Owners see and change every repeating announcement of the gym; a manager only
 * those they made.
 */
final class RepeatingAnnouncementPolicy
{
    public function __construct(private CurrentStaff $currentStaff) {}

    public function viewAny(User $user): bool
    {
        return $this->schedulesOffers($this->staffFor($user));
    }

    public function create(User $user): bool
    {
        return $this->schedulesOffers($this->staffFor($user));
    }

    public function view(User $user, RepeatingAnnouncement $repeatingAnnouncement): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->schedulesOffers($staff) && $repeatingAnnouncement->organization_id === $staff->organization_id
            && ($staff->role === StaffRole::Owner || $repeatingAnnouncement->created_by_staff_id === $staff->id);
    }

    public function update(User $user, RepeatingAnnouncement $repeatingAnnouncement): bool
    {
        return $this->view($user, $repeatingAnnouncement);
    }

    /**
     * The user's staff record in the current gym, if they are acting there.
     */
    private function staffFor(User $user): ?Staff
    {
        $staff = $this->currentStaff->get();

        return $staff->user()->is($user) ? $staff : null;
    }

    private function schedulesOffers(?Staff $staff): bool
    {
        return $staff !== null && in_array($staff->role, [StaffRole::Owner, StaffRole::Manager], true);
    }
}
