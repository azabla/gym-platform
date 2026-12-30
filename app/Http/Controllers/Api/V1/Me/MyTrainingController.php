<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\CurrentMember;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Me\AskForTrainingSessionRequest;
use App\Http\Requests\Api\V1\Me\CancelForAFeeRequest;
use App\Http\Requests\Api\V1\Me\PayMyTrainingRequest;
use App\Http\Resources\V1\Me\MyPaymentLinkResource;
use App\Http\Resources\V1\Me\MyTrainingPackResource;
use App\Http\Resources\V1\Me\MyTrainingSessionResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The signed-in member's personal training in the members app (ADR 0052):
 * their packs with the sessions left, each pack's sessions, asking for a
 * session for the trainer to confirm, and cancelling one in the
 * time the gym allows (ADR 0082).
 */
class MyTrainingController extends Controller
{
    /**
     * The member's training at the gym, newest first.
     */
    public function index(CurrentMember $currentMember): AnonymousResourceCollection
    {
        $packs = TrainingPack::query()
            ->where('member_id', $currentMember->get()->id)
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        MyTrainingPackResource::loadDetails(...$packs->all());

        return MyTrainingPackResource::collection($packs);
    }

    /**
     * One of the member's training packs, with its sessions, newest first.
     */
    public function show(CurrentMember $currentMember, int $trainingPack): MyTrainingPackResource
    {
        $pack = TrainingPack::query()->where('member_id', $currentMember->get()->id)->findOrFail($trainingPack);
        $pack->load(['sessions' => fn ($sessions) => $sessions->orderByDesc('starts_at')]);

        MyTrainingPackResource::loadDetails($pack);

        return new MyTrainingPackResource($pack);
    }

    /**
     * Pay what is owed on the training (ADR 0053): its open payment link,
     * which staff may have created, or a new one for everything still due,
     * at the training's branch; `pay` chooses `due_now` or `all`, as for a
     * membership. The app opens its checkout URL.
     */
    public function pay(PayMyTrainingRequest $request): JsonResponse
    {
        $openPaymentLink = $request->openPaymentLink();

        if ($openPaymentLink !== null) {
            return (new MyPaymentLinkResource($openPaymentLink->load(MyPaymentLinkResource::RELATIONS)))->response();
        }

        $request->paymentLinkToReplace()?->cancelForAnotherPlan();

        try {
            $paymentLink = PaymentLink::openForTraining($request->pack(), $request->amount(), $request->pack()->branch, null, $request->chapaAccount(), route('api.v1.chapa.callback'));
        } catch (UniqueConstraintViolationException) {
            // A second tap opened the link first; training has one open link at a time.
            $paymentLink = PaymentLink::query()->whereBelongsTo($request->pack())->whereNull('training_package_id')->pending()->sole();

            return (new MyPaymentLinkResource($paymentLink->load(MyPaymentLinkResource::RELATIONS)))->response();
        }

        return (new MyPaymentLinkResource($paymentLink->load(MyPaymentLinkResource::RELATIONS)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * The trainer's free start times on a day (ADR 0054), for the member to
     * tap one and ask for it: ?date=YYYY-MM-DD and ?minutes= from the
     * training's session_lengths. Each with the gym's offset.
     */
    public function freeTimes(Request $request, CurrentMember $currentMember, CurrentOrganization $currentOrganization, int $trainingPack): JsonResponse
    {
        $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['required', 'integer', Rule::in(TrainingSession::LENGTHS)],
        ]);

        $pack = TrainingPack::query()->where('member_id', $currentMember->get()->id)->findOrFail($trainingPack);
        $timezone = $currentOrganization->get()->timezone;

        return response()->json(['data' => array_map(
            fn (CarbonImmutable $startsAt): string => $startsAt->setTimezone($timezone)->toIso8601String(),
            $pack->freeTimes(CarbonImmutable::parse($request->string('date')->toString()), $request->integer('minutes'), CarbonImmutable::now()),
        )]);
    }

    /**
     * Ask for a session at a time. It waits for the trainer to confirm or
     * decline; the member is told either way.
     */
    public function ask(AskForTrainingSessionRequest $request): JsonResponse
    {
        $session = $request->pack()->book($request->startsAt(), $request->integer('minutes'), null, CarbonImmutable::now());

        return (new MyTrainingSessionResource($session))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Cancel a session asked for, or a booked one until its
     * `cancel_until`, which each gym sets (ADR 0082). It goes back to the
     * training, and the trainer is told. Later it costs `cancel_fee_now` when
     * the gym has a fee: send that amount as `fee`, such as "150.00", once the
     * member agreed (`422` on `fee` otherwise, ADR 0087).
     */
    public function cancel(CancelForAFeeRequest $request, CurrentMember $currentMember, int $trainingSession): MyTrainingSessionResource
    {
        $session = TrainingSession::query()->where('member_id', $currentMember->get()->id)->findOrFail($trainingSession);

        MissedFees::cancelAsTheMember($session, $request->fee(), CarbonImmutable::now());

        return new MyTrainingSessionResource($session->refresh());
    }
}
