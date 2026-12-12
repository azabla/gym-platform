<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Audiences\AudienceMembers;
use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Audiences\StoreAudienceRequest;
use App\Http\Requests\Api\V1\Audiences\UpdateAudienceRequest;
use App\Http\Resources\V1\AudienceResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class AudienceController extends Controller
{
    /** How many members a single audience lists. */
    private const MEMBERS_SHOWN = 50;

    /**
     * The gym's audiences by name, 25 per page, each with how many members
     * it holds now at the staff member's branches (ADR 0065). ?archived=1
     * lists the archived ones.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Audience::class);

        $request->validate(['archived' => ['nullable', 'boolean']]);

        $page = Audience::query()
            ->when($request->boolean('archived'), fn ($query) => $query->onlyTrashed())
            ->with('createdBy.user')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25);
        $counts = AudienceMembers::countsOf($page->items(), $currentStaff->get());

        foreach ($page->items() as $audience) {
            $audience->setAttribute('members_count', $counts[$audience->id] ?? 0);
        }

        return AudienceResource::collection($page);
    }

    /**
     * Save an audience: a name and the Members list's filters as rules.
     */
    public function store(StoreAudienceRequest $request, CurrentStaff $currentStaff): JsonResponse
    {
        $audience = Audience::named($currentStaff->get(), $request->string('name')->toString(), $request->audienceRules());

        return (new AudienceResource($this->withMembers($audience, $currentStaff)))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One audience, with how many it holds now and its first 50 members.
     */
    public function show(Audience $audience, CurrentStaff $currentStaff): AudienceResource
    {
        Gate::authorize('view', $audience);

        return new AudienceResource($this->withMembers($audience, $currentStaff));
    }

    /**
     * Change its name or rules: only the fields sent.
     */
    public function update(UpdateAudienceRequest $request, Audience $audience, CurrentStaff $currentStaff): AudienceResource
    {
        $audience->change(
            $request->has('name') ? $request->string('name')->toString() : null,
            $request->has('rules') ? $request->audienceRules() : null,
        );

        return new AudienceResource($this->withMembers($audience, $currentStaff));
    }

    /**
     * Archive it, so it can't be chosen again.
     */
    public function archive(Audience $audience, CurrentStaff $currentStaff): AudienceResource
    {
        Gate::authorize('delete', $audience);

        $audience->delete();

        return new AudienceResource($this->withMembers($audience, $currentStaff));
    }

    public function restore(Audience $audience, CurrentStaff $currentStaff): AudienceResource
    {
        Gate::authorize('restore', $audience);

        $audience->restore();

        return new AudienceResource($this->withMembers($audience, $currentStaff));
    }

    private function withMembers(Audience $audience, CurrentStaff $currentStaff): Audience
    {
        $members = AudienceMembers::of($audience, $currentStaff->get());
        $audience->setAttribute('members_count', (clone $members)->count());
        $audience->setRelation('firstMembers', $members->orderBy('full_name')->limit(self::MEMBERS_SHOWN)->get());

        return $audience->load('createdBy.user');
    }
}
