<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Billing\Models\Payment;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Every invoice still owed on after its due date, as of today (ADR 0072).
 */
class OverdueInvoicesReportRequest extends ReportRequest
{
    /**
     * Owners, managers and accountants: the roles that see the gym's money.
     */
    public function authorize(): bool
    {
        return $this->user()->can('export', Payment::class);
    }

    /**
     * Optionally one branch the staff member works at.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'branch_id' => $this->periodRules()['branch_id'],
        ];
    }
}
