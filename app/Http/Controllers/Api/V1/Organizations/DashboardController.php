<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Dashboards\StaffDashboard;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Dashboard\ShowDashboardRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    /**
     * The gym at a glance for the period (today by default): money taken and
     * owed, check-ins, members, leads, and memberships about to run out. Money
     * and leads are shown only to the roles that see them, and staff who work at some
     * branches see only those. See ADR 0014.
     */
    public function __invoke(ShowDashboardRequest $request, CurrentOrganization $currentOrganization, StaffDashboard $dashboard): JsonResponse
    {
        return response()->json(['data' => $dashboard->sections(
            $currentOrganization->get(),
            $request->from(),
            $request->to(),
            $request->branchIds(),
            $request->seesMoney(),
            Gate::allows('viewAny', Lead::class),
        )]);
    }
}
