<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Exceptions\AgreementRefused;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ClassPassResource;
use App\Http\Resources\V1\MembershipResource;
use App\Http\Resources\V1\TrainingPackResource;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Paying in parts in the staff app (ADR 0077), as in the panel: agreeing how
 * a member pays what is owed on a membership, training or a class pass, and
 * ending it. Both answer with what is paid in parts, and what the rules or
 * the gym's limits refuse is a 422.
 */
class PaymentAgreementController extends Controller
{
    public function __construct(private readonly CurrentStaff $currentStaff) {}

    /**
     * Agree the parts for a membership: each a day and an amount, adding up
     * to what is owed. Any agreement running for it is replaced, and the
     * member is told. Receptionists stay within the gym's limits.
     */
    public function store(Request $request, Membership $membership): JsonResponse
    {
        $this->agree($request, $membership);
        MembershipResource::loadDetails($membership);

        return (new MembershipResource($membership))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Agree the parts for personal training, as for a membership.
     */
    public function storeForTraining(Request $request, TrainingPack $trainingPack): JsonResponse
    {
        $this->agree($request, $trainingPack);
        TrainingPackResource::loadDetails($trainingPack);

        return (new TrainingPackResource($trainingPack))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Agree the parts for a class pass, as for a membership.
     */
    public function storeForClassPass(Request $request, ClassPass $classPass): JsonResponse
    {
        $this->agree($request, $classPass);
        ClassPassResource::loadDetails($classPass);

        return (new ClassPassResource($classPass))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * End the parts agreed for a membership, with the reason why: the money
     * is still owed, with no dates. Owners and managers only.
     */
    public function end(Request $request, Membership $membership): MembershipResource
    {
        $this->endAgreementOn($request, $membership);
        MembershipResource::loadDetails($membership);

        return new MembershipResource($membership);
    }

    /**
     * End the parts agreed for personal training, as for a membership.
     */
    public function endForTraining(Request $request, TrainingPack $trainingPack): TrainingPackResource
    {
        $this->endAgreementOn($request, $trainingPack);
        TrainingPackResource::loadDetails($trainingPack);

        return new TrainingPackResource($trainingPack);
    }

    /**
     * End the parts agreed for a class pass, as for a membership.
     */
    public function endForClassPass(Request $request, ClassPass $classPass): ClassPassResource
    {
        $this->endAgreementOn($request, $classPass);
        ClassPassResource::loadDetails($classPass);

        return new ClassPassResource($classPass);
    }

    private function agree(Request $request, Membership|TrainingPack|ClassPass $sale): void
    {
        Gate::authorize('view', $sale);
        Gate::authorize('create', PaymentAgreement::class);

        $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.PaymentAgreement::MOST_PARTS],
            'parts.*' => ['required', 'array:due_on,amount'],
            'parts.*.due_on' => ['required', 'date_format:Y-m-d'],
            'parts.*.amount' => ['required', 'bail', new ValidMoneyAmount],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $parts = [];

        foreach ((array) $request->input('parts') as $part) {
            $parts[] = [
                'due_on' => CarbonImmutable::parse((string) $part['due_on']),
                'amount' => Money::of((string) $part['amount'], $sale->price->currency),
            ];
        }

        PaymentAgreement::agree($sale, $parts, $this->currentStaff->get(), $request->filled('note') ? $request->string('note')->toString() : null);
    }

    private function endAgreementOn(Request $request, Membership|TrainingPack|ClassPass $sale): void
    {
        Gate::authorize('view', $sale);

        $running = PaymentAgreement::runningFor($sale);
        Gate::authorize($running === null ? 'viewAny' : 'end', $running ?? PaymentAgreement::class);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);

        if ($running === null) {
            throw AgreementRefused::noneRunning();
        }

        $running->end($this->currentStaff->get(), $request->string('reason')->toString());
    }
}
