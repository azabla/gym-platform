<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Policies;

use App\Domains\Identity\Models\User;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;

/**
 * Owners and managers, who give promo codes (ADR 0030), schedule offers
 * for later (ADR 0064). Owners see and change every scheduled offer of the
 * gym; a manager only those they scheduled.
 */
final class ScheduledOfferPolicy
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

    public function view(User $user, ScheduledOffer $scheduledOffer): bool
    {
        $staff = $this->staffFor($user);

        return $staff !== null && $this->schedulesOffers($staff) && $scheduledOffer->organization_id === $staff->organization_id
            && ($staff->role === StaffRole::Owner || $scheduledOffer->scheduled_by_staff_id === $staff->id);
    }

    public function update(User $user, ScheduledOffer $scheduledOffer): bool
    {
        return $this->view($user, $scheduledOffer);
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
