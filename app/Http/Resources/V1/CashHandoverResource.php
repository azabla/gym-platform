<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Receipts\CashHandoverSlip;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cash handed over from a drawer or banked (ADR 0070): from whom, where,
 * how much, to whom or which deposit, and where it stands. A banked one
 * with a slip has a link to it that works for a few minutes.
 *
 * @mixin CashHandover
 */
class CashHandoverResource extends JsonResource
{
    /**
     * The relations a handover response shows.
     */
    public const RELATIONS = ['staff.user', 'toStaff.user', 'branch'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'status' => $this->status()->value,
            'amount' => $this->amount,
            'branch' => ['id' => $this->branch->id, 'name' => $this->branch->name],
            'from' => ['id' => $this->staff->id, 'name' => $this->staff->user?->name],
            'to' => $this->toStaff === null ? null : ['id' => $this->toStaff->id, 'name' => $this->toStaff->user?->name],
            'bank_reference' => $this->bank_reference,
            'slip_url' => app(CashHandoverSlip::class)->urlFor($this->resource),
            'note' => $this->note,
            'handed_at' => $this->handed_at->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'flagged_unconfirmed' => $this->flagged_unconfirmed_at !== null,
            'counted' => $this->cash_count_id !== null,
        ];
    }
}
