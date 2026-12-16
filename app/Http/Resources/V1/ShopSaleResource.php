<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\ShopSaleLine;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sale at the desk shop, for the staff app (ADR 0073): its number, branch,
 * member (null for a walk-in), lines, total, and how it is paid: its
 * payments, or the invoice it is on.
 *
 * @mixin ShopSale
 */
class ShopSaleResource extends JsonResource
{
    /**
     * Load everything the response shows, one query a relation however many
     * sales.
     */
    public static function loadDetails(ShopSale ...$sales): void
    {
        (new Collection($sales))->load(['member', 'branch', 'lines', 'invoice', 'payments', 'soldBy.user']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->label(),
            'member' => $this->member === null ? null : ['id' => $this->member_id, 'full_name' => $this->member->full_name, 'phone' => (string) $this->member->phone],
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'sold_on' => $this->sold_on->toDateString(),
            'lines' => $this->lines->map(fn (ShopSaleLine $line): array => [
                'id' => $line->id,
                'product_id' => $line->product_id,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
                'amount' => $line->amount,
            ])->values()->all(),
            'total' => $this->total,
            'invoice' => $this->invoice === null ? null : ['id' => $this->invoice_id, 'number' => $this->invoice->label()],
            'payments' => $this->payments->sortBy('id')->map(fn (Payment $payment): array => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'method' => $payment->method,
                'amount' => $payment->amount,
                'voided' => $payment->voided_at !== null,
            ])->values()->all(),
            'sold_by' => ['id' => $this->sold_by_staff_id, 'name' => (string) $this->soldBy?->user?->name],
            'voided' => $this->voided_at === null ? null : ['at' => $this->voided_at->toIso8601String(), 'reason' => $this->void_reason],
        ];
    }
}
