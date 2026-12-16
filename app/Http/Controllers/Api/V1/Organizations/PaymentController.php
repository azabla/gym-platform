<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Payments\ListPaymentsRequest;
use App\Http\Requests\Api\V1\Payments\StorePaymentRequest;
use App\Http\Requests\Api\V1\Payments\VoidPaymentRequest;
use App\Http\Resources\V1\PaymentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PaymentController extends Controller
{
    /**
     * The gym's payments and refunds, newest first, 25 per page. The optional
     * filters are the first and last day paid (?from= and ?to=), ?branch_id=,
     * ?method= and ?member_id=. The totals in meta cover every page; voided
     * payments are listed but don't count.
     */
    public function index(ListPaymentsRequest $request): AnonymousResourceCollection
    {
        $payments = Payment::query()
            ->when($request->filled('from'), fn ($query) => $query->where('paid_on', '>=', $request->string('from')->toString()))
            ->when($request->filled('to'), fn ($query) => $query->where('paid_on', '<=', $request->string('to')->toString()))
            ->takenAtAnyOf($request->branchIds())
            ->when($request->filled('method'), fn ($query) => $query->where('method', $request->string('method')->toString()))
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')));

        $page = (clone $payments)
            ->orderByDesc('paid_on')
            ->orderByDesc('receipt_number')
            ->paginate(25)
            ->withQueryString();

        PaymentResource::loadDetails(...$page->items());

        return PaymentResource::collection($page)->additional([
            'meta' => ['totals' => Payment::totalsOf($payments)],
        ]);
    }

    /**
     * Record a payment towards the membership. Responds with its receipt.
     */
    public function store(StorePaymentRequest $request, Membership $membership, CurrentStaff $currentStaff): JsonResponse
    {
        $payment = Payment::receive(
            paidFor: $membership,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            receivedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($payment);

        return (new PaymentResource($payment))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Record a payment towards a member's training (ADR 0052). Responds with its receipt.
     */
    public function storeForTraining(StorePaymentRequest $request, TrainingPack $trainingPack, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('view', $trainingPack);

        $payment = Payment::receive(
            paidFor: $trainingPack,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            receivedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($payment);

        return (new PaymentResource($payment))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Record a payment towards a member's class pass (ADR 0057). Responds with its receipt.
     */
    public function storeForClassPass(StorePaymentRequest $request, ClassPass $classPass, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('view', $classPass);

        $payment = Payment::receive(
            paidFor: $classPass,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            receivedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($payment);

        return (new PaymentResource($payment))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Record a payment towards an invoice (ADR 0071). Responds with its receipt.
     */
    public function storeForInvoice(StorePaymentRequest $request, Invoice $invoice, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('pay', $invoice);

        $payment = Payment::receive(
            paidFor: $invoice,
            amount: $request->amount(),
            method: $request->paymentMethod(),
            reference: $request->reference(),
            branch: $request->branch(),
            paidOn: $request->paidOn(),
            receivedBy: $currentStaff->get(),
        );
        PaymentResource::loadDetails($payment);

        return (new PaymentResource($payment))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One payment or refund of the gym, as a receipt.
     */
    public function show(Payment $payment): PaymentResource
    {
        Gate::authorize('view', $payment);

        PaymentResource::loadDetails($payment);

        return new PaymentResource($payment);
    }

    /**
     * Void the payment or refund, because it was recorded by mistake, with a
     * reason. It stays on record but no longer counts.
     */
    public function void(VoidPaymentRequest $request, Payment $payment, CurrentStaff $currentStaff): PaymentResource
    {
        $payment->void($currentStaff->get(), $request->string('reason')->toString());
        PaymentResource::loadDetails($payment);

        return new PaymentResource($payment);
    }
}
