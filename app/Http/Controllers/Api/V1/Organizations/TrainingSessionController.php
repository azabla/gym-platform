<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\TrainingSessionResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Training sessions in the staff app (ADR 0052): a day's or a week's,
 * booking one, marking it done or no-show, confirming or declining one a
 * member asked for, and cancelling. Times are given with the gym's offset.
 */
class TrainingSessionController extends Controller
{
    /**
     * Sessions by their time, 50 a page. Filters: ?from= and ?to= (days where
     * the gym is), ?trainer_id=, ?member_id=, ?status=.
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', TrainingSession::class);

        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'trainer_id' => ['nullable', 'integer'],
            'member_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(TrainingSessionStatus::class)],
        ]);

        $timezone = $currentOrganization->get()->timezone;

        return TrainingSessionResource::collection(
            TrainingSession::query()
                ->seenBy($currentStaff->get())
                ->when($request->filled('from'), fn ($query) => $query->where('starts_at', '>=', CarbonImmutable::parse($request->string('from')->toString(), $timezone)->utc()))
                ->when($request->filled('to'), fn ($query) => $query->where('starts_at', '<', CarbonImmutable::parse($request->string('to')->toString(), $timezone)->addDay()->utc()))
                ->when($request->filled('trainer_id'), fn ($query) => $query->where('trainer_staff_id', $request->integer('trainer_id')))
                ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
                ->with(TrainingSessionResource::RELATIONS)
                ->orderBy('starts_at')
                ->paginate(50)
        );
    }

    /**
     * Book a session of the training with its trainer: starts_at with the
     * gym's offset (such as 2026-12-02T07:00:00+03:00), minutes from the
     * lengths offered, and an optional note for the trainer.
     */
    public function store(Request $request, TrainingPack $trainingPack, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('book', $trainingPack);

        $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'minutes' => ['required', 'integer', Rule::in(TrainingSession::LENGTHS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $session = $trainingPack->book(
            CarbonImmutable::parse($request->string('starts_at')->toString())->utc(),
            $request->integer('minutes'),
            $currentStaff->get(),
            CarbonImmutable::now(),
            $request->filled('note') ? $request->string('note')->toString() : null,
        );

        return (new TrainingSessionResource($session->load(TrainingSessionResource::RELATIONS)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Mark a booked session done, once it has started.
     */
    public function done(TrainingSession $trainingSession, CurrentStaff $currentStaff): TrainingSessionResource
    {
        Gate::authorize('update', $trainingSession);
        $trainingSession->markDone($currentStaff->get(), CarbonImmutable::now());

        return self::answer($trainingSession);
    }

    /**
     * Mark a booked session a no-show, once it has started.
     */
    public function noShow(TrainingSession $trainingSession, CurrentStaff $currentStaff): TrainingSessionResource
    {
        Gate::authorize('update', $trainingSession);
        $trainingSession->markNoShow($currentStaff->get(), CarbonImmutable::now());

        return self::answer($trainingSession);
    }

    /**
     * Confirm a session the member asked for; they are told.
     */
    public function confirm(TrainingSession $trainingSession, CurrentStaff $currentStaff): TrainingSessionResource
    {
        Gate::authorize('update', $trainingSession);
        $trainingSession->confirm($currentStaff->get(), CarbonImmutable::now());

        return self::answer($trainingSession);
    }

    /**
     * Decline a session the member asked for; they are told to ask for another time.
     */
    public function decline(TrainingSession $trainingSession, CurrentStaff $currentStaff): TrainingSessionResource
    {
        Gate::authorize('update', $trainingSession);
        $trainingSession->decline($currentStaff->get(), CarbonImmutable::now());

        return self::answer($trainingSession);
    }

    /**
     * Cancel a booked or asked-for session; it goes back to the training and
     * the member is told. Too late to be free, they are charged its
     * `cancel_fee_now` unless `charge_fee` is false (ADR 0087).
     */
    public function cancel(Request $request, TrainingSession $trainingSession, CurrentStaff $currentStaff): TrainingSessionResource
    {
        Gate::authorize('update', $trainingSession);
        $request->validate(['charge_fee' => ['sometimes', 'boolean']]);
        MissedFees::cancelAsStaff($trainingSession, $currentStaff->get(), $request->boolean('charge_fee', true), CarbonImmutable::now());

        return self::answer($trainingSession);
    }

    private static function answer(TrainingSession $session): TrainingSessionResource
    {
        return new TrainingSessionResource($session->refresh()->load(TrainingSessionResource::RELATIONS));
    }
}
