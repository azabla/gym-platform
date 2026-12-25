<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the gym spent (ADR 0047). branch is null for the whole gym;
 * receipt_url works for a few minutes; recorded_by is null for a repeating
 * expense recorded by itself.
 *
 * @mixin Expense
 */
class ExpenseResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => ['id' => $this->category->id, 'name' => $this->category->displayName()],
            'amount' => $this->amount,
            'paid_on' => $this->paid_on->toDateString(),
            'method' => $this->method->value,
            'from_drawer' => $this->from_drawer,
            'branch' => $this->branch === null ? null : ['id' => $this->branch->id, 'name' => $this->branch->name],
            'payee' => $this->payee,
            'reference' => $this->reference,
            'note' => $this->note,
            'receipt_url' => app(ExpenseReceipt::class)->urlFor($this->resource),
            'recorded_by' => $this->recordedBy === null ? null : ['id' => $this->recordedBy->id, 'name' => $this->recordedBy->user->name],
            'repeating_expense_id' => $this->repeating_expense_id,
            'staff_pay' => $this->staff_pay_kind === null ? null : ['kind' => $this->staff_pay_kind->value, 'month' => $this->staff_pay_month?->format('Y-m')],
            'voided' => $this->voided_at !== null,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'void_reason' => $this->void_reason,
        ];
    }
}
