<?php

declare(strict_types=1);

namespace App\Filament\Staff;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Enums\SuspensionCause;
use App\Domains\Organizations\Models\GymSuspension;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Filament\Staff\Support\SupportAccess;
use Carbon\CarbonImmutable;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * A user signed in to the staff panel. Identity doesn't know about gyms, so the
 * panel's view of a user lives here: the gyms they work at are their tenants.
 * See ADR 0017.
 */
#[Table('users')]
class PanelUser extends User implements FilamentUser, HasTenants
{
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->staffRecords()->exists() || $this->visitedAGymLately();
    }

    /**
     * @return Collection<int, Organization>
     */
    public function getTenants(Panel $panel): Collection
    {
        // Gyms that aren't paused first, so signing in lands on one (ADR 0043).
        return Organization::query()
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $this->staffRecords()->select('organization_id'))
                ->orWhereIn('id', $this->supportVisits()->select('organization_id')))
            ->orderByRaw('suspended_at IS NOT NULL')
            ->orderBy('name')
            ->get();
    }

    /**
     * Whether every gym the user works at is paused, so there is nowhere to
     * sign in to (ADR 0043). An owner of a gym the platform paused for an
     * unpaid bill still signs in, to see what to pay (ADR 0045), and so does
     * an owner of a closed gym not yet erased, to download its data (ADR 0048).
     */
    public function worksOnlyAtPausedGyms(): bool
    {
        $worksAtAnActiveGym = Organization::query()
            ->active()
            ->whereIn('id', $this->staffRecords()->select('organization_id'))
            ->exists();

        return ! $worksAtAnActiveGym && ! $this->ownsAGymPausedForAnUnpaidBill() && ! $this->ownsAClosedGymNotYetErased();
    }

    private function ownsAClosedGymNotYetErased(): bool
    {
        return Organization::query()
            ->whereNotNull('closed_at')
            ->whereNull('erased_at')
            ->whereIn('id', $this->staffRecords()->where('role', StaffRole::Owner)->select('organization_id'))
            ->exists();
    }

    private function ownsAGymPausedForAnUnpaidBill(): bool
    {
        return GymSuspension::query()->acrossOrganizations()
            ->whereNull('resumed_at')
            ->where('cause', SuspensionCause::UnpaidBill)
            ->whereIn('organization_id', $this->staffRecords()->where('role', StaffRole::Owner)->select('organization_id'))
            ->exists();
    }

    /**
     * A gym the user works at, or one a platform admin visited lately to help
     * (ADR 0048): the panel then checks the visit is still open.
     */
    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Organization
            && ($this->staffRecords()->where('organization_id', $tenant->getKey())->exists() || SupportAccess::visitedLately($this, $tenant));
    }

    /**
     * Whether the user is staff at any gym, rather than only visiting one
     * to help.
     */
    public function worksAtAGym(): bool
    {
        return $this->staffRecords()->exists();
    }

    /**
     * Whether a platform admin visited any gym to help lately, open or not:
     * the gym's pages then let them in, or send them back to the admin panel
     * once the visit is over (ADR 0048).
     */
    private function visitedAGymLately(): bool
    {
        return $this->is_platform_admin === true && SupportVisit::query()->acrossOrganizations()
            ->where('user_id', $this->getKey())
            ->where('started_at', '>', CarbonImmutable::now()->subHours(SupportAccess::ENDED_NOTICE_HOURS))
            ->exists();
    }

    /**
     * A platform admin's open support visits (ADR 0048).
     *
     * @return Builder<SupportVisit>
     */
    private function supportVisits(): Builder
    {
        return SupportVisit::query()->acrossOrganizations()->where('user_id', $this->getKey())->open();
    }

    /**
     * The user's staff records in every gym.
     *
     * @return Builder<Staff>
     */
    private function staffRecords(): Builder
    {
        return Staff::query()->acrossOrganizations()->where('user_id', $this->getKey());
    }
}
