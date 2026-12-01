<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Payments\StoreRefundRequest;
use App\Http\Resources\V1\PaymentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class RefundController extends Controller
{
    /**
     * Give money back on the cancelled membership. Responds with the refund's
     * receipt.
     */
    public function store(StoreRefundRequest $request, Membership $membership, CurrentStaff $currentStaff): JsonResponse
    {
        $refund = Payment::refund(
            paidFor: $membership,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            refundedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($refund);

        return (new PaymentResource($refund))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Give money back on cancelled training (ADR 0052). Responds with the
     * refund's receipt.
     */
    public function storeForTraining(StoreRefundRequest $request, TrainingPack $trainingPack, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('view', $trainingPack);

        $refund = Payment::refund(
            paidFor: $trainingPack,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            refundedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($refund);

        return (new PaymentResource($refund))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Refund money for a cancelled class pass (ADR 0057).
     */
    public function storeForClassPass(StoreRefundRequest $request, ClassPass $classPass, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('view', $classPass);

        $refund = Payment::refund(
            paidFor: $classPass,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            refundedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($refund);

        return (new PaymentResource($refund))->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
