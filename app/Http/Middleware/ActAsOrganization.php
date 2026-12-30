<?php

namespace App\Http\Middleware;

use App\Domains\Identity\Enums\SignInApp;
use App\Domains\Identity\SignIns;
use App\Domains\Organizations\Exceptions\GymSuspended;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acts as the organization whose slug is in the URL ({organization}), for that
 * organization's signed-in staff only. See ADR 0004.
 *
 * It runs before route-model binding (see bootstrap/app.php), so models bound
 * from the URL are already limited to this organization. An unknown slug and an
 * organization the user doesn't work at both get the same 404, so slugs can't be
 * probed. The slug is then removed from the route parameters, so controllers
 * receive only their own.
 *
 * A members app sign-in, made with an SMS code and no password, doesn't open
 * the staff API: it gets the 401 of someone not signed in (ADR 0088).
 */
class ActAsOrganization
{
    public function __construct(
        private CurrentOrganization $currentOrganization,
        private CurrentStaff $currentStaff,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (SignIns::appOf($request->user()->currentAccessToken()) !== SignInApp::Staff) {
            throw new AuthenticationException;
        }

        $staff = Staff::query()
            ->acrossOrganizations()
            ->whereBelongsTo($request->user())
            ->whereRelation('organization', 'slug', $request->route('organization'))
            ->with('organization')
            ->first();

        abort_if($staff === null, Response::HTTP_NOT_FOUND);

        // Only the gym's own staff learn that it is paused or closed; everyone else got the 404 above (ADR 0043, ADR 0048).
        if ($staff->organization->isSuspended()) {
            throw GymSuspended::forStaffOf($staff->organization->isClosed());
        }

        $this->currentOrganization->set($staff->organization);
        $this->currentStaff->set($staff);
        $request->route()->forgetParameter('organization');

        return $next($request);
    }
}
