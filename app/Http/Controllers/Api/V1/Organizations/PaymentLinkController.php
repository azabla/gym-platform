<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Payments\CancelPaymentLinkRequest;
use App\Http\Requests\Api\V1\Payments\CheckPaymentLinkRequest;
use App\Http\Requests\Api\V1\Payments\ListPaymentLinksRequest;
use App\Http\Requests\Api\V1\Payments\MarkPaymentLinkRefundedRequest;
use App\Http\Requests\Api\V1\Payments\SendPaymentLinkRequest;
use App\Http\Requests\Api\V1\Payments\StorePaymentLinkRequest;
use App\Http\Resources\V1\PaymentLinkResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class PaymentLinkController extends Controller
{
    /**
     * The gym's payment links, newest first, 25 per page. The optional filters
     * are ?status= and ?member_id=.
     */
    public function index(ListPaymentLinksRequest $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        $paymentLinks = PaymentLink::query()
            ->forAnyOf($currentStaff->get()->limitedToBranchIds())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        PaymentLinkResource::loadDetails(...$paymentLinks->items());

        return PaymentLinkResource::collection($paymentLinks);
    }

    /**
     * Create a link to Chapa's payment page for what the member owes on the
     * membership, or the amount sent. Staff share its checkout URL with the
     * member.
     */
    public function store(StorePaymentLinkRequest $request, Membership $membership, CurrentStaff $currentStaff): JsonResponse
    {
        $paymentLink = PaymentLink::open(
            membership: $membership,
            amount: $request->amount(),
            branch: $request->branch(),
            createdBy: $currentStaff->get(),
            chapaAccount: $request->chapaAccount(),
            callbackUrl: route('api.v1.chapa.callback'),
        );
        PaymentLinkResource::loadDetails($paymentLink);

        return (new PaymentLinkResource($paymentLink))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Open a payment link for what the member owes on their training (ADR 0053).
     */
    public function storeForTraining(StorePaymentLinkRequest $request, TrainingPack $trainingPack, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('view', $trainingPack);

        $paymentLink = PaymentLink::openForTraining($trainingPack, $request->amount(), $request->branch(), $currentStaff->get(), $request->chapaAccount(), route('api.v1.chapa.callback'));
        PaymentLinkResource::loadDetails($paymentLink);

        return (new PaymentLinkResource($paymentLink))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Open a Chapa link for what is owed on a member's class pass (ADR 0057).
     */
    public function storeForClassPass(StorePaymentLinkRequest $request, ClassPass $classPass, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('view', $classPass);

        $paymentLink = PaymentLink::openForClassPass($classPass, $request->amount(), $request->branch(), $currentStaff->get(), $request->chapaAccount(), route('api.v1.chapa.callback'));
        PaymentLinkResource::loadDetails($paymentLink);

        return (new PaymentLinkResource($paymentLink))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Open a Chapa link for what is owed on an invoice (ADR 0071).
     */
    public function storeForInvoice(StorePaymentLinkRequest $request, Invoice $invoice, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('pay', $invoice);

        $paymentLink = PaymentLink::openForInvoice($invoice, $request->amount(), $request->branch(), $currentStaff->get(), $request->chapaAccount(), route('api.v1.chapa.callback'));
        PaymentLinkResource::loadDetails($paymentLink);

        return (new PaymentLinkResource($paymentLink))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One payment link of the gym.
     */
    public function show(PaymentLink $paymentLink): PaymentLinkResource
    {
        Gate::authorize('view', $paymentLink);

        PaymentLinkResource::loadDetails($paymentLink);

        return new PaymentLinkResource($paymentLink);
    }

    /**
     * Cancel the open link, for example because the member paid another way.
     */
    public function cancel(CancelPaymentLinkRequest $request, PaymentLink $paymentLink, CurrentStaff $currentStaff): PaymentLinkResource
    {
        $paymentLink->cancel($currentStaff->get());
        PaymentLinkResource::loadDetails($paymentLink);

        return new PaymentLinkResource($paymentLink);
    }

    /**
     * Mark that the gym gave back money Chapa took when nothing was due, with
     * an optional note such as Chapa's refund reference (ADR 0031).
     */
    public function refunded(MarkPaymentLinkRefundedRequest $request, PaymentLink $paymentLink, CurrentStaff $currentStaff): PaymentLinkResource
    {
        $paymentLink->markRefunded($currentStaff->get(), $request->filled('note') ? $request->string('note')->toString() : null);
        PaymentLinkResource::loadDetails($paymentLink);

        return new PaymentLinkResource($paymentLink);
    }

    /**
     * Text the open link to the member's phone, for members without the app.
     * The SMS goes out through the queue (ADR 0031).
     */
    public function sms(SendPaymentLinkRequest $request, PaymentLink $paymentLink): JsonResponse
    {
        $paymentLink->sendToMember(CarbonImmutable::now());
        PaymentLinkResource::loadDetails($paymentLink);

        return (new PaymentLinkResource($paymentLink))->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /**
     * Ask Chapa now whether the member has paid, and record the payment if
     * so, for when Chapa's own call didn't arrive.
     */
    public function check(CheckPaymentLinkRequest $request, PaymentLink $paymentLink): PaymentLinkResource
    {
        $paymentLink->check($request->chapaAccount());
        PaymentLinkResource::loadDetails($paymentLink);

        return new PaymentLinkResource($paymentLink);
    }
}
