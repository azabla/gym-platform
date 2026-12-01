<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Classes\Enums\ClassPassStatus;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Concerns\SalePricing;
use App\Http\Resources\V1\ClassPassResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Class passes in the staff app (ADR 0057), as in the panel: the passes on
 * sale, members' passes, selling and cancelling one. Payments, refunds and
 * payment links for a pass go through class-passes/{id}/payments, /refunds
 * and /payment-link.
 */
class ClassPassController extends Controller
{
    /**
     * The class passes on sale, cheapest first, with the classes each covers;
     * ?branch_id= for those sold at one branch.
     */
    public function types(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ClassPassType::class);

        $request->validate(['branch_id' => ['nullable', 'integer']]);

        return response()->json(['data' => ClassPassType::query()
            ->with('classTypes')
            ->when($request->filled('branch_id'), fn ($query) => $query->onSaleAt($request->integer('branch_id')))
            ->orderBy('price_minor')
            ->get()
            ->map(fn (ClassPassType $passType): array => [
                'id' => $passType->id,
                'name' => $passType->name,
                'description' => $passType->description,
                'classes_count' => $passType->classes_count,
                'valid_days' => $passType->valid_days,
                'price' => $passType->price,
                'covers_every_class' => $passType->covers_every_class,
                'class_types' => $passType->covers_every_class ? [] : $passType->classTypes->sortBy('name')->map(fn (ClassType $classType): array => ['id' => $classType->id, 'name' => $classType->name])->values()->all(),
                'branch_ids' => $passType->limitedToBranchIds(),
            ])
            ->all()]);
    }

    /**
     * Members' class passes, newest first. Filters: ?member_id=, ?status=
     * (active, used_up, expired, cancelled).
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ClassPass::class);

        $request->validate([
            'member_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(ClassPassStatus::class)],
        ]);

        $today = $currentOrganization->get()->today();
        $passes = ClassPass::query()
            ->seenBy($currentStaff->get())
            ->withClassCounts()
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->when($request->filled('status'), fn ($passes) => $passes->filter(fn (ClassPass $pass): bool => $pass->statusOn($today)->value === $request->string('status')->toString())->values());

        ClassPassResource::loadDetails(...$passes->all());

        return ClassPassResource::collection($passes);
    }

    /**
     * Sell a pass to a member at a branch, from today. What the class rules
     * refuse is a 422.
     */
    public function store(Request $request, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('create', ClassPass::class);

        $request->validate([
            'member_id' => ['required', 'integer'],
            'class_pass_type_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($currentStaff->get()->branchesWorkedAt()->modelKeys())],
            ...SalePricing::rules(),
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $member = Member::query()->findOrFail($request->integer('member_id'));
        $passType = ClassPassType::query()->withTrashed()->findOrFail($request->integer('class_pass_type_id'));

        $pass = ClassPass::sell(
            $member,
            $passType,
            Branch::query()->findOrFail($request->integer('branch_id')),
            $currentStaff->get(),
            SalePricing::priceFor($request, $member, new Sale(SaleKind::ClassPass, $passType->id, $passType->name, $passType->price)),
        );

        ClassPassResource::loadDetails($pass);

        return (new ClassPassResource($pass))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(ClassPass $classPass): ClassPassResource
    {
        Gate::authorize('view', $classPass);

        ClassPassResource::loadDetails($classPass);

        return new ClassPassResource($classPass);
    }

    /**
     * Cancel the pass, with the reason why: nothing more is owed and it no
     * longer books classes. Money paid is then refunded with
     * POST class-passes/{id}/refunds.
     */
    public function cancel(Request $request, ClassPass $classPass, CurrentStaff $currentStaff): ClassPassResource
    {
        Gate::authorize('cancel', $classPass);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $classPass->cancel($currentStaff->get(), $request->string('reason')->toString());

        ClassPassResource::loadDetails($classPass->refresh());

        return new ClassPassResource($classPass);
    }
}
