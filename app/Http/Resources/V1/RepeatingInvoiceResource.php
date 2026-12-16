<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Shared\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invoice raised again every month or week (ADR 0072): the member, the
 * branch, its lines and total, when it repeats and its next run, and its
 * last 10 invoices.
 *
 * @mixin RepeatingInvoice
 */
class RepeatingInvoiceResource extends JsonResource
{
    public const RELATIONS = ['member', 'branch', 'createdBy.user'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'member' => ['id' => $this->member_id, 'full_name' => $this->member->full_name, 'phone' => (string) $this->member->phone],
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'lines' => array_map(fn (array $line): array => [
                'charge_id' => $line['charge_id'],
                'description' => $line['description'],
                'quantity' => $line['quantity'],
                'unit_price' => Money::ofMinor($line['unit_price_minor'], $this->total->currency),
            ], $this->lines),
            'total' => $this->total,
            'due_after_days' => $this->due_after_days,
            'note' => $this->note,
            'frequency' => $this->frequency,
            'day' => $this->day,
            'time' => $this->time,
            'starts_on' => $this->starts_on->toDateString(),
            'next_run_at' => $this->next_run_at?->toIso8601String(),
            'stopped' => $this->stopped_at !== null,
            'stopped_at' => $this->stopped_at?->toIso8601String(),
            'stop_reason' => $this->stop_reason,
            'created_by' => ['id' => $this->created_by_staff_id, 'name' => (string) $this->createdBy?->user?->name],
            'invoices' => $this->whenLoaded('invoices', fn () => $this->invoices->map(fn (Invoice $invoice): array => [
                'id' => $invoice->id,
                'number' => $invoice->label(),
                'issued_on' => $invoice->issued_on->toDateString(),
                'due_on' => $invoice->due_on?->toDateString(),
                'cancelled' => $invoice->cancelled_at !== null,
            ])->values()),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
