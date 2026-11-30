<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * One branch's day, for closing up (ADR 0050): a branch the staff member
 * works at, and a day, today unless given.
 */
class DailyClosingReportRequest extends ReportRequest
{
    /**
     * Owners, managers and accountants: the roles that see the gym's money.
     */
    public function authorize(): bool
    {
        return $this->user()->can('export', Payment::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['required', ...$this->periodRules()['branch_id']],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('branch_id'));
    }

    public function day(): CarbonImmutable
    {
        return $this->filled('date') ? CarbonImmutable::parse($this->string('date')->toString()) : app(CurrentOrganization::class)->get()->today();
    }
}
