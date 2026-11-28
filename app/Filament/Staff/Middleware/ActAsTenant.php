<?php

declare(strict_types=1);

namespace App\Filament\Staff\Middleware;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Exceptions\GymSuspended;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Organizations\Tenancy\CurrentSupportVisit;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Filament\Admin\Resources\Gyms\GymResource;
use App\Filament\Staff\Pages\PlatformBill;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\SupportAccess;
use App\Http\Controllers\ClosedGymData;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acts as the gym chosen in the staff panel, as ActAsOrganization does for the
 * API: it sets the current organization and the signed-in user's staff record
 * there, so scoped queries and the policies work. Filament has already checked
 * that the user works at the gym. See ADR 0017.
 */
class ActAsTenant
{
    public function __construct(
        private CurrentOrganization $currentOrganization,
        private CurrentStaff $currentStaff,
        private CurrentSupportVisit $currentSupportVisit,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $organization = Filament::getTenant();

        abort_unless($organization instanceof Organization, Response::HTTP_NOT_FOUND);

        $staff = Staff::query()
            ->acrossOrganizations()
            ->where('user_id', $request->user()?->getAuthIdentifier())
            ->whereBelongsTo($organization)
            ->first();

        // A platform admin on a support visit sees the gym as an owner would, read-only, paused or not (ADR 0048).
        if ($staff === null) {
            return $this->asSupport($request, $organization, $next);
        }

        // A paused gym says so, in the staff member's language, with their other gyms (ADR 0043).
        if ($organization->isSuspended()) {
            // Inside a gym Filament also scopes staff to it, so the other gyms are read without any scope.
            // An owner of a gym paused for an unpaid bill sees what to pay to reopen it (ADR 0045).
            $unpaid = $staff->role === StaffRole::Owner && $organization->isSuspendedForUnpaidBill()
                ? GymInvoice::query()->acrossOrganizations()->open()->where('organization_id', $organization->getKey())->orderBy('due_on')->get()
                : collect();

            return response()->view('staff-panel.paused', [
                'gym' => $organization,
                'message' => GymSuspended::forStaffOf($organization->isClosed())->getMessage(),
                // An owner of a closed gym downloads its data until it is erased (ADR 0048).
                'downloads' => $staff->role === StaffRole::Owner && $organization->isClosed() && ! $organization->isErased()
                    ? ClosedGymData::linksFor($organization)
                    : [],
                'eraseOn' => $organization->erase_on === null ? null : Dates::long($organization->erase_on),
                'unpaid' => $unpaid,
                'payTo' => PlatformBill::payTo(),
                'otherGyms' => Organization::query()
                    ->active()
                    ->whereIn('id', Staff::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('user_id', $request->user()?->getAuthIdentifier())->select('organization_id'))
                    ->orderBy('name')
                    ->get(),
            ], Response::HTTP_FORBIDDEN);
        }

        $staff->setRelation('organization', $organization);
        $this->currentOrganization->set($organization);
        $this->currentStaff->set($staff);

        return $next($request);
    }

    /**
     * A platform admin with an open support visit to the gym acts as an
     * owner who can change nothing. One whose visit ended is signed out of
     * the staff panel and sent back to the gym in the admin panel.
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function asSupport(Request $request, Organization $organization, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, Response::HTTP_NOT_FOUND);

        $visit = SupportVisit::openFor($user, $organization);

        if ($visit === null) {
            abort_unless(SupportAccess::visitedLately($user, $organization), Response::HTTP_NOT_FOUND);

            Auth::guard('staff_panel')->logout();

            return redirect()->to(GymResource::getUrl('view', ['record' => $organization], panel: 'admin'));
        }

        $this->currentOrganization->set($organization);
        $this->currentStaff->set(SupportAccess::staffFor($user, $organization));
        $this->currentSupportVisit->set($visit);

        return $next($request);
    }
}
