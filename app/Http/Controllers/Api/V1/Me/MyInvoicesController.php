<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceLine;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\CurrentMember;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Me\PayMyInvoiceRequest;
use App\Http\Resources\V1\Me\MyPaymentLinkResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Invoices in the members app (ADR 0071): what the gym has charged the
 * member for, what is still owed on each, and paying it through Chapa.
 */
class MyInvoicesController extends Controller
{
    /**
     * The member's invoices, newest first, each with its lines, where it
     * stands and what is still owed.
     */
    public function index(CurrentMember $currentMember, CurrentOrganization $currentOrganization): JsonResponse
    {
        $invoices = Invoice::query()->where('member_id', $currentMember->get()->id)->with(['lines', 'branch'])->orderByDesc('number')->get();
        $balances = Payment::balancesOfInvoices($invoices->all());
        $today = $currentOrganization->get()->today();

        return response()->json(['data' => $invoices->map(fn (Invoice $invoice): array => self::describe($invoice, $balances[$invoice->id], $today))->values()->all()]);
    }

    /**
     * One of the member's invoices. Another member's isn't found.
     */
    public function show(CurrentMember $currentMember, CurrentOrganization $currentOrganization, int $invoice): JsonResponse
    {
        $found = Invoice::query()->where('member_id', $currentMember->get()->id)->with(['lines', 'branch'])->findOrFail($invoice);

        return response()->json(['data' => self::describe($found, Payment::balanceOf($found), $currentOrganization->get()->today())]);
    }

    /**
     * Pay what is owed on the invoice: its open link, or a new one for
     * everything still due.
     */
    public function pay(PayMyInvoiceRequest $request): JsonResponse
    {
        $openPaymentLink = $request->openPaymentLink();

        if ($openPaymentLink !== null) {
            return $this->answer($openPaymentLink);
        }

        try {
            $paymentLink = PaymentLink::openForInvoice($request->invoice(), $request->amount(), $request->invoice()->branch, null, $request->chapaAccount(), route('api.v1.chapa.callback'));
        } catch (UniqueConstraintViolationException) {
            // A second tap opened the link first; an invoice has one open link at a time.
            return $this->answer(PaymentLink::query()->whereBelongsTo($request->invoice())->pending()->sole());
        }

        return $this->answer($paymentLink)->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * @return array<string, mixed>
     */
    private static function describe(Invoice $invoice, MembershipBalance $balance, CarbonImmutable $today): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->label(),
            'status' => $invoice->statusWith($balance),
            'issued_on' => $invoice->issued_on->toDateString(),
            'due_on' => $invoice->due_on?->toDateString(),
            'overdue' => $invoice->isOverdueWith($balance, $today),
            'branch' => ['id' => $invoice->branch_id, 'name' => $invoice->branch->name],
            'lines' => $invoice->lines->map(fn (InvoiceLine $line): array => [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'amount' => $line->amount,
            ])->values()->all(),
            'note' => $invoice->note,
            'repeating' => $invoice->repeating_invoice_id !== null,
            'total' => $invoice->total,
            'amount_paid' => $balance->amountPaid,
            'balance_due' => $balance->balanceDue,
            'cancelled' => $invoice->cancelled_at !== null,
        ];
    }

    private function answer(PaymentLink $paymentLink): JsonResponse
    {
        return (new MyPaymentLinkResource($paymentLink->load(MyPaymentLinkResource::RELATIONS)))->response();
    }
}
