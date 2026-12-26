<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Concerns\ProgressFields;
use App\Http\Resources\V1\MeasurementResource;
use App\Http\Resources\V1\ProgressGoalResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A member's progress in the staff app (ADR 0074), as on their page in the
 * panel: for owners, managers at the member's home branch and the member's
 * trainers (with a training pack with them); everyone else gets a 403.
 */
class MemberProgressController extends Controller
{
    /**
     * Where the member stands: the measures there are, the latest of each
     * measured with the first and the change since, the BMI and open goals.
     */
    public function show(Member $member): JsonResponse
    {
        Gate::authorize('track', [Measurement::class, $member]);

        return response()->json(['data' => ProgressFields::overviewOf($member)]);
    }

    /**
     * The member's measurements, newest first, 50 a page; with ?measure=
     * only the days it was measured, oldest first, for a chart.
     */
    public function measurements(Request $request, Member $member): AnonymousResourceCollection
    {
        Gate::authorize('track', [Measurement::class, $member]);

        $request->validate(['measure' => ['nullable', Rule::enum(Measure::class)]]);
        $measure = $request->enum('measure', Measure::class);

        $measurements = Measurement::query()
            ->where('member_id', $member->id)
            ->with('recordedBy.user')
            ->when($measure !== null, fn ($query) => $query->whereNotNull($measure?->value)->orderBy('taken_on')->orderBy('id'))
            ->when($measure === null, fn ($query) => $query->orderByDesc('taken_on')->orderByDesc('id'))
            ->paginate(50);

        return MeasurementResource::collection($measurements);
    }

    /**
     * Record the day's measurements for the member: taken_on (not after the
     * gym's today) and any of the measures, with a note. A goal reached is
     * marked and the member told. Refusals are 422s on the field.
     */
    public function record(Request $request, Member $member, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('record', [Measurement::class, $member]);

        $measurement = ProgressFields::record($request, $member, $currentStaff->get());

        return (new MeasurementResource($measurement->load('recordedBy.user')))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Delete an entry recorded by mistake: the staff member's own, or any
     * for owners and managers.
     */
    public function destroy(Measurement $measurement): Response
    {
        Gate::authorize('delete', $measurement);

        $measurement->delete();

        return response()->noContent();
    }

    /**
     * The member's goals, open first, then the newest.
     */
    public function goals(Member $member): AnonymousResourceCollection
    {
        Gate::authorize('track', [Measurement::class, $member]);

        $goals = ProgressGoal::query()
            ->where('member_id', $member->id)
            ->orderByRaw('reached_at IS NULL AND stopped_at IS NULL DESC')
            ->orderByDesc('id')
            ->get();
        ProgressGoalResource::loadDetails(...$goals->all());

        return ProgressGoalResource::collection($goals);
    }

    /**
     * Set the member a goal: measure, target and an optional by_on, from the
     * measure's latest value. Refusals are 422s.
     */
    public function setGoal(Request $request, Member $member, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('record', [Measurement::class, $member]);

        $goal = ProgressFields::setGoal($request, $member, $currentStaff->get());
        ProgressGoalResource::loadDetails($goal);

        return (new ProgressGoalResource($goal))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Stop following an open goal. It stays in the member's history.
     */
    public function stopGoal(ProgressGoal $progressGoal): ProgressGoalResource
    {
        Gate::authorize('track', [Measurement::class, $progressGoal->member]);

        $progressGoal->stop();
        ProgressGoalResource::loadDetails($progressGoal->refresh());

        return new ProgressGoalResource($progressGoal);
    }
}
