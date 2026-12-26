<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Members\CurrentMember;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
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
use Illuminate\Validation\Rule;

/**
 * The member's own progress in the members app (ADR 0074): their body
 * measurements, whoever recorded them, and their goals. They record their
 * own, delete only those they recorded, and set and stop goals; their
 * trainers, owners and managers do the same from the panel and staff app.
 */
class MyProgressController extends Controller
{
    /**
     * Where the member stands: the measures there are (units and limits),
     * the latest of each measured with the first and the change since, the
     * BMI, and the open goals. While can_record is false the gym's platform
     * plan doesn't include progress (ADR 0081): what is there is shown, and
     * recording or setting a goal is refused.
     */
    public function show(CurrentMember $currentMember, Packages $packages): JsonResponse
    {
        return response()->json(['data' => [...ProgressFields::overviewOf($currentMember->get()), 'can_record' => $packages->includes(Feature::Progress)]]);
    }

    /**
     * The member's measurements, newest first, 50 a page. With ?measure=
     * (weight, waist, …) only the days it was measured, oldest first, for a
     * chart.
     */
    public function measurements(Request $request, CurrentMember $currentMember): AnonymousResourceCollection
    {
        $request->validate(['measure' => ['nullable', Rule::enum(Measure::class)]]);
        $measure = $request->enum('measure', Measure::class);

        $measurements = Measurement::query()
            ->where('member_id', $currentMember->get()->id)
            ->with('recordedBy.user')
            ->when($measure !== null, fn ($query) => $query->whereNotNull($measure?->value)->orderBy('taken_on')->orderBy('id'))
            ->when($measure === null, fn ($query) => $query->orderByDesc('taken_on')->orderByDesc('id'))
            ->paginate(50);

        return MeasurementResource::collection($measurements);
    }

    /**
     * Record the day's measurements: taken_on (not after today) and any of
     * the measures, with a note. A goal the values reach is marked reached
     * and the member told. What the rules refuse (nothing measured, a value
     * out of its range) is a 422 on the field.
     */
    public function record(Request $request, CurrentMember $currentMember, Packages $packages): JsonResponse
    {
        $packages->requireForMembers(Feature::Progress);
        $measurement = ProgressFields::record($request, $currentMember->get(), null);

        return (new MeasurementResource($measurement))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Delete a measurement the member recorded themselves; one recorded by
     * staff is theirs to delete.
     */
    public function destroy(CurrentMember $currentMember, int $measurement): Response
    {
        $found = Measurement::query()->where('member_id', $currentMember->get()->id)->findOrFail($measurement);
        abort_if($found->recorded_by_staff_id !== null, Response::HTTP_FORBIDDEN, __('Only the staff member who recorded it, an owner or a manager can delete it.'));

        $found->delete();

        return response()->noContent();
    }

    /**
     * The member's goals, open first, then the newest.
     */
    public function goals(CurrentMember $currentMember): AnonymousResourceCollection
    {
        $goals = ProgressGoal::query()
            ->where('member_id', $currentMember->get()->id)
            ->orderByRaw('reached_at IS NULL AND stopped_at IS NULL DESC')
            ->orderByDesc('id')
            ->get();
        ProgressGoalResource::loadDetails(...$goals->all());

        return ProgressGoalResource::collection($goals);
    }

    /**
     * Set a goal: measure, target and an optional by_on, from the measure's
     * latest value. One open goal a measure; refused as a 422 when nothing
     * is measured to start from or the target is already reached.
     */
    public function setGoal(Request $request, CurrentMember $currentMember, Packages $packages): JsonResponse
    {
        $packages->requireForMembers(Feature::Progress);
        $goal = ProgressFields::setGoal($request, $currentMember->get(), null);
        ProgressGoalResource::loadDetails($goal);

        return (new ProgressGoalResource($goal))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Stop following an open goal, whoever set it. It stays in the history.
     */
    public function stopGoal(CurrentMember $currentMember, int $goal): ProgressGoalResource
    {
        $found = ProgressGoal::query()->where('member_id', $currentMember->get()->id)->findOrFail($goal);
        $found->stop();
        ProgressGoalResource::loadDetails($found->refresh());

        return new ProgressGoalResource($found);
    }
}
