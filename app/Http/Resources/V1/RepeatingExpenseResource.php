<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An expense recorded by itself every month on its day (ADR 0047). next_on
 * is null once it is stopped or has ended.
 *
 * @mixin RepeatingExpense
 */
class RepeatingExpenseResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $today = Organization::query()->findOrFail($this->organization_id)->today();

        return [
            'id' => $this->id,
            'category' => ['id' => $this->category->id, 'name' => $this->category->displayName()],
            'amount' => $this->amount,
            'method' => $this->method->value,
            'branch' => $this->branch === null ? null : ['id' => $this->branch->id, 'name' => $this->branch->name],
            'payee' => $this->payee,
            'note' => $this->note,
            'day_of_month' => $this->day_of_month,
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            'last_recorded_on' => $this->last_recorded_on?->toDateString(),
            'next_on' => $this->nextOn($today)?->toDateString(),
            'stopped' => $this->stopped_at !== null,
        ];
    }
}
