<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Audiences\AudienceMembers;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ScheduledOffers\StoreScheduledOfferRequest;
use App\Http\Requests\Api\V1\ScheduledOffers\UpdateScheduledOfferRequest;
use App\Http\Resources\V1\ScheduledOfferResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ScheduledOfferController extends Controller
{
    /**
     * Offers scheduled for later, latest first by when they go, 25 per page
     * (ADR 0064). Managers see the ones they scheduled. Filter:
     * ?status=scheduled|given|cancelled.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ScheduledOffer::class);

        $request->validate(['status' => ['nullable', Rule::enum(ScheduledOfferStatus::class)]]);

        $page = ScheduledOffer::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('status'), fn ($query) => match (ScheduledOfferStatus::from($request->string('status')->toString())) {
                ScheduledOfferStatus::Scheduled => $query->whereNull('sent_at')->whereNull('cancelled_at')->whereNull('not_given_at'),
                ScheduledOfferStatus::Given => $query->whereNotNull('sent_at'),
                ScheduledOfferStatus::Cancelled => $query->whereNotNull('cancelled_at'),
                ScheduledOfferStatus::NotGiven => $query->whereNotNull('not_given_at'),
            })
            ->withCount('members')
            ->with(ScheduledOfferResource::RELATIONS)
            ->orderByDesc('send_at')
            ->orderByDesc('id')
            ->paginate(25);

        return ScheduledOfferResource::collection($page);
    }

    /**
     * Schedule one offer for many members (ADR 0064): the same fields as
     * giving it now (POST promo-code-offers), and send_at, a time in the
     * future, for member_ids or a saved audience_id (ADR 0065), whose members
     * are worked out when it goes; one over 500 members now is refused.
     * Members not of this gym are left out; those not allowed a code when it
     * goes are skipped then. With no ends_on, codes last from the day it
     * goes as long as the gym chose, 30 days at first.
     */
    public function store(StoreScheduledOfferRequest $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        $sendAt = $request->sendAt();
        $givenOn = CarbonImmutable::parse($sendAt->setTimezone($currentOrganization->get()->timezone)->toDateString());

        $staff = $currentStaff->get();
        $endsOn = $request->endsOn() ?? $givenOn->addDays(GymRules::of($currentOrganization->get())->promo_code_days);
        $note = $request->filled('note') ? $request->string('note')->toString() : null;
        $audience = $request->audience();

        $scheduled = $audience === null
            ? ScheduledOffer::schedule(
                $staff,
                $request->members(),
                $sendAt,
                $request->string('offer')->toString(),
                $request->string('discount')->toString(),
                $endsOn,
                coversPlans: $request->boolean('covers_plans', true),
                coversTraining: $request->boolean('covers_training', true),
                coversClassPasses: $request->boolean('covers_class_passes', true),
                note: $note,
            )
            : ScheduledOffer::scheduleFor(
                $staff,
                $audience,
                AudienceMembers::of($audience, $staff)->count(),
                $sendAt,
                $request->string('offer')->toString(),
                $request->string('discount')->toString(),
                $endsOn,
                coversPlans: $request->boolean('covers_plans', true),
                coversTraining: $request->boolean('covers_training', true),
                coversClassPasses: $request->boolean('covers_class_passes', true),
                note: $note,
            );

        return (new ScheduledOfferResource($scheduled->load([...ScheduledOfferResource::RELATIONS, 'members'])))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One scheduled offer, with the members chosen.
     */
    public function show(ScheduledOffer $scheduledOffer): ScheduledOfferResource
    {
        Gate::authorize('view', $scheduledOffer);

        return new ScheduledOfferResource($scheduledOffer->load([...ScheduledOfferResource::RELATIONS, 'members']));
    }

    /**
     * Change a scheduled offer's terms or time: only the fields that are
     * sent. Its members stay as chosen.
     */
    public function update(UpdateScheduledOfferRequest $request, ScheduledOffer $scheduledOffer): ScheduledOfferResource
    {
        $scheduledOffer->edit($request->changes());

        return new ScheduledOfferResource($scheduledOffer->load(ScheduledOfferResource::RELATIONS));
    }

    /**
     * Cancel a scheduled offer, so no code is given.
     */
    public function cancel(ScheduledOffer $scheduledOffer): ScheduledOfferResource
    {
        Gate::authorize('update', $scheduledOffer);

        if (! $scheduledOffer->cancel()) {
            throw ScheduledOfferRefused::alreadyGoneOut();
        }

        return new ScheduledOfferResource($scheduledOffer->load(ScheduledOfferResource::RELATIONS));
    }
}
