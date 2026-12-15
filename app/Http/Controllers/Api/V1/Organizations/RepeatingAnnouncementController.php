<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Repeats\StoreRepeatingAnnouncementRequest;
use App\Http\Requests\Api\V1\Repeats\UpdateRepeatingAnnouncementRequest;
use App\Http\Resources\V1\RepeatingAnnouncementResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class RepeatingAnnouncementController extends Controller
{
    /** How many recent runs a repeating announcement shows. */
    private const RUNS_SHOWN = 10;

    /**
     * Announcements repeating to a saved audience, by next run, 25 per page (ADR
     * 0066). Managers see those they made. ?stopped=1 lists stopped ones.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', RepeatingAnnouncement::class);

        $request->validate(['stopped' => ['nullable', 'boolean']]);

        $page = RepeatingAnnouncement::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('stopped'), fn ($query) => $request->boolean('stopped') ? $query->whereNotNull('stopped_at') : $query->whereNull('stopped_at'))
            ->with('audience')
            ->orderBy('next_run_at')
            ->orderBy('id')
            ->paginate(25);

        return RepeatingAnnouncementResource::collection($page);
    }

    /**
     * Start an announcement repeating to a saved audience: monthly on a day
     * from 1 to 28 or weekly on a weekday (1 is Monday), at a time in the
     * gym's time zone.
     */
    public function store(StoreRepeatingAnnouncementRequest $request, CurrentStaff $currentStaff): JsonResponse
    {
        $repeating = RepeatingAnnouncement::start(
            $currentStaff->get(),
            Audience::query()->withTrashed()->findOrFail($request->integer('audience_id')),
            $request->repetition(),
            $request->string('title')->toString(),
            $request->string('body')->toString(),
        );

        return (new RepeatingAnnouncementResource($this->withDetails($repeating)))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One repeating announcement, with its last 10 runs.
     */
    public function show(RepeatingAnnouncement $repeatingAnnouncement): RepeatingAnnouncementResource
    {
        Gate::authorize('view', $repeatingAnnouncement);

        return new RepeatingAnnouncementResource($this->withDetails($repeatingAnnouncement));
    }

    /**
     * Change the fields sent; runs already made keep what they say.
     */
    public function update(UpdateRepeatingAnnouncementRequest $request, RepeatingAnnouncement $repeatingAnnouncement): RepeatingAnnouncementResource
    {
        $repeatingAnnouncement->change($request->changes());

        return new RepeatingAnnouncementResource($this->withDetails($repeatingAnnouncement));
    }

    /**
     * Stop it: no more runs, and the run already made is cancelled.
     */
    public function stop(RepeatingAnnouncement $repeatingAnnouncement): RepeatingAnnouncementResource
    {
        Gate::authorize('update', $repeatingAnnouncement);

        $repeatingAnnouncement->stop();

        return new RepeatingAnnouncementResource($this->withDetails($repeatingAnnouncement));
    }

    private function withDetails(RepeatingAnnouncement $repeating): RepeatingAnnouncement
    {
        return $repeating->load(['audience', 'runs' => fn ($runs) => $runs->latest('send_at')->limit(self::RUNS_SHOWN)]);
    }
}
