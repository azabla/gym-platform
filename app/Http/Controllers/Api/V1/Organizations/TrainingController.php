<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\TrainingPackStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Concerns\SalePricing;
use App\Http\Resources\V1\TrainingPackageResource;
use App\Http\Resources\V1\TrainingPackResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Personal training in the staff app (ADR 0052), as in the panel: the
 * packages on sale, members' training, selling it and cancelling it.
 * Staff limited to some branches see the training sold at theirs; a
 * trainer only the training they give, without its money.
 */
class TrainingController extends Controller
{
    /**
     * The training packages on sale, cheapest first; ?branch_id= for those
     * sold at one branch.
     */
    public function packages(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', TrainingPackage::class);

        $request->validate(['branch_id' => ['nullable', 'integer']]);

        return TrainingPackageResource::collection(
            TrainingPackage::query()
                ->when($request->filled('branch_id'), fn ($query) => $query->onSaleAt($request->integer('branch_id')))
                ->orderBy('price_minor')
                ->get()
        );
    }

    /**
     * Members' training, newest first. Filters: ?member_id=, ?trainer_id=,
     * ?status= (upcoming, active, used_up, expired, cancelled).
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', TrainingPack::class);

        $request->validate([
            'member_id' => ['nullable', 'integer'],
            'trainer_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(TrainingPackStatus::class)],
        ]);

        $today = $currentOrganization->get()->today();
        $packs = TrainingPack::query()
            ->seenBy($currentStaff->get())
            ->withSessionCounts()
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->when($request->filled('trainer_id'), fn ($query) => $query->where('trainer_staff_id', $request->integer('trainer_id')))
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->when($request->filled('status'), fn ($packs) => $packs->filter(fn (TrainingPack $pack): bool => $pack->statusOn($today)->value === $request->string('status')->toString())->values());

        TrainingPackResource::loadDetails(...$packs->all());

        return TrainingPackResource::collection($packs);
    }

    /**
     * Sell a package to a member, trained by a trainer at a branch, from
     * today or a later day (the first day defaults to today). What the
     * training rules refuse is a 422.
     */
    public function store(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('create', TrainingPack::class);

        $request->validate([
            'member_id' => ['required', 'integer'],
            'training_package_id' => ['required', 'integer'],
            'trainer_staff_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($currentStaff->get()->branchesWorkedAt()->modelKeys())],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            ...SalePricing::rules(),
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $member = Member::query()->findOrFail($request->integer('member_id'));
        $package = TrainingPackage::query()->findOrFail($request->integer('training_package_id'));

        $pack = TrainingPack::sell(
            $member,
            $package,
            Staff::query()->findOrFail($request->integer('trainer_staff_id')),
            Branch::query()->findOrFail($request->integer('branch_id')),
            $request->filled('starts_on') ? CarbonImmutable::parse($request->string('starts_on')->toString()) : $currentOrganization->get()->today(),
            $currentStaff->get(),
            SalePricing::priceFor($request, $member, new Sale(SaleKind::Training, $package->id, $package->name, $package->price)),
        );

        TrainingPackResource::loadDetails($pack);

        return (new TrainingPackResource($pack))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(TrainingPack $trainingPack): TrainingPackResource
    {
        Gate::authorize('view', $trainingPack);

        TrainingPackResource::loadDetails($trainingPack);

        return new TrainingPackResource($trainingPack);
    }

    /**
     * The trainer's free start times on a day (ADR 0054): ?date=YYYY-MM-DD and
     * ?minutes=, each with the gym's offset, for booking one.
     */
    public function freeTimes(Request $request, TrainingPack $trainingPack, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('view', $trainingPack);

        $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['required', 'integer', Rule::in(TrainingSession::LENGTHS)],
        ]);

        $timezone = $currentOrganization->get()->timezone;

        return response()->json(['data' => array_map(
            fn (CarbonImmutable $startsAt): string => $startsAt->setTimezone($timezone)->toIso8601String(),
            $trainingPack->freeTimes(CarbonImmutable::parse($request->string('date')->toString()), $request->integer('minutes'), CarbonImmutable::now()),
        )]);
    }

    /**
     * Cancel the training, with the reason why: nothing more is owed and no
     * more sessions are booked. Money paid is then refunded with
     * POST training-packs/{id}/refunds.
     */
    public function cancel(Request $request, TrainingPack $trainingPack, CurrentStaff $currentStaff): TrainingPackResource
    {
        Gate::authorize('cancel', $trainingPack);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $trainingPack->cancel($currentStaff->get(), $request->string('reason')->toString());

        TrainingPackResource::loadDetails($trainingPack->refresh());

        return new TrainingPackResource($trainingPack);
    }
}
