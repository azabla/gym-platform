<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceLine;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invoice raised to a member, for the staff app (ADR 0071): its number,
 * member, branch, lines, dates and note, and from its payments what is paid
 * and owed and where it stands.
 *
 * @mixin Invoice
 */
class InvoiceResource extends JsonResource
{
    /**
     * Load everything the response shows, one query a relation however many
     * invoices.
     */
    public static function loadDetails(Invoice ...$invoices): void
    {
        (new Collection($invoices))->load(['member', 'branch', 'lines', 'issuedBy.user']);

        $balances = Payment::balancesOfInvoices($invoices);

        foreach ($invoices as $invoice) {
            $invoice->setRelation('balance', $balances[$invoice->id]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var MembershipBalance $balance */
        $balance = $this->relationLoaded('balance') ? $this->getRelation('balance') : Payment::balanceOf($this->resource);

        return [
            'id' => $this->id,
            'number' => $this->label(),
            'member' => ['id' => $this->member_id, 'full_name' => $this->member->full_name, 'phone' => (string) $this->member->phone],
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'status' => $this->statusWith($balance),
            'issued_on' => $this->issued_on->toDateString(),
            'due_on' => $this->due_on?->toDateString(),
            'overdue' => $this->isOverdueWith($balance, app(CurrentOrganization::class)->get()->today()),
            'lines' => $this->lines->map(fn (InvoiceLine $line): array => [
                'id' => $line->id,
                'charge_id' => $line->charge_id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'amount' => $line->amount,
            ])->values()->all(),
            'total' => $this->total,
            'amount_paid' => $balance->amountPaid,
            'balance_due' => $balance->balanceDue,
            'note' => $this->note,
            'repeating' => $this->repeating_invoice_id === null ? null : ['id' => $this->repeating_invoice_id],
            'issued_by' => $this->issued_by_staff_id === null ? null : ['id' => $this->issued_by_staff_id, 'name' => (string) $this->issuedBy?->user?->name],
            'cancelled' => $this->cancelled_at === null ? null : ['at' => $this->cancelled_at->toIso8601String(), 'reason' => $this->cancel_reason],
        ];
    }
}
