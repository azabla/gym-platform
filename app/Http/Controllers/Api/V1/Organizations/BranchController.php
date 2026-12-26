<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Branches\StoreBranchRequest;
use App\Http\Requests\Api\V1\Branches\UpdateBranchRequest;
use App\Http\Resources\V1\BranchResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class BranchController extends Controller
{
    /**
     * The branches the signed-in staff member works at, with their opening
     * hours and closures from today to 60 days ahead.
     */
    public function index(CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        $staff = $currentStaff->get();

        return BranchResource::collection($staff->branchesWorkedAt()->load(Branch::withHoursAndClosuresFrom($staff->organization->today())));
    }

    /**
     * Add a branch to the gym, always open until it is given opening hours.
     * Owners only (ADR 0023). `403 PACKAGE_LIMIT` when the gym's platform
     * plan has no room for another (ADR 0081).
     */
    public function store(StoreBranchRequest $request, Packages $packages): BranchResource
    {
        $packages->requireRoomFor(Limit::Branches);
        $branch = Branch::query()->create($request->validated());

        return new BranchResource($branch->load('openingHours'));
    }

    /**
     * Change the branch's name, code or address.
     */
    public function update(UpdateBranchRequest $request, Branch $branch): BranchResource
    {
        $branch->update(Arr::except($request->validated(), ['cash_float']));

        if ($request->has('cash_float')) {
            $branch->setCashFloat(Money::of($request->string('cash_float')->toString()));
        }

        return new BranchResource($branch->load('openingHours'));
    }

    /**
     * One branch, if the signed-in staff member works at it.
     */
    public function show(Branch $branch): BranchResource
    {
        Gate::authorize('view', $branch);

        return new BranchResource($branch->load(Branch::withHoursAndClosuresFrom($branch->organization->today())));
    }
}
