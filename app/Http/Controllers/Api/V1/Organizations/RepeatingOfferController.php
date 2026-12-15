<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Repeats\StoreRepeatingOfferRequest;
use App\Http\Requests\Api\V1\Repeats\UpdateRepeatingOfferRequest;
use App\Http\Resources\V1\RepeatingOfferResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class RepeatingOfferController extends Controller
{
    /** How many recent runs a repeating offer shows. */
    private const RUNS_SHOWN = 10;

    /**
     * Offers repeating to a saved audience, by next run, 25 per page (ADR
     * 0066). Managers see those they made. ?stopped=1 lists stopped ones.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', RepeatingOffer::class);

        $request->validate(['stopped' => ['nullable', 'boolean']]);

        $page = RepeatingOffer::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('stopped'), fn ($query) => $request->boolean('stopped') ? $query->whereNotNull('stopped_at') : $query->whereNull('stopped_at'))
            ->with('audience')
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->paginate(25);

        return RepeatingOfferResource::collection($page);
    }

    /**
     * Start an offer repeating to a saved audience: monthly on a day from 1
     * to 28 or weekly on a weekday (1 is Monday), at a time in the gym's
     * time zone. Each run's codes last valid_days (14 unless sent).
     */
    public function store(StoreRepeatingOfferRequest $request, CurrentStaff $currentStaff): JsonResponse
    {
        $repeating = RepeatingOffer::start(
            $currentStaff->get(),
            Audience::query()->withTrashed()->findOrFail($request->integer('audience_id')),
            $request->repetition(),
            $request->string('offer')->toString(),
            $request->string('discount')->toString(),
            validDays: $request->integer('valid_days', RepeatingOffer::VALID_DAYS),
            coversPlans: $request->boolean('covers_plans', true),
            coversTraining: $request->boolean('covers_training', true),
            coversClassPasses: $request->boolean('covers_class_passes', true),
            note: $request->filled('note') ? $request->string('note')->toString() : null,
        );

        return (new RepeatingOfferResource($this->withDetails($repeating)))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One repeating offer, with its last 10 runs.
     */
    public function show(RepeatingOffer $repeatingOffer): RepeatingOfferResource
    {
        Gate::authorize('view', $repeatingOffer);

        return new RepeatingOfferResource($this->withDetails($repeatingOffer));
    }

    /**
     * Change the fields sent; runs already made keep their own terms.
     */
    public function update(UpdateRepeatingOfferRequest $request, RepeatingOffer $repeatingOffer): RepeatingOfferResource
    {
        $repeatingOffer->change($request->changes());

        return new RepeatingOfferResource($this->withDetails($repeatingOffer));
    }

    /**
     * Stop it: no more runs, and the run already made is cancelled.
     */
    public function stop(RepeatingOffer $repeatingOffer): RepeatingOfferResource
    {
        Gate::authorize('update', $repeatingOffer);

        $repeatingOffer->stop();

        return new RepeatingOfferResource($this->withDetails($repeatingOffer));
    }

    private function withDetails(RepeatingOffer $repeating): RepeatingOffer
    {
        return $repeating->load(['audience', 'runs' => fn ($runs) => $runs->latest('send_at')->limit(self::RUNS_SHOWN)]);
    }
}
