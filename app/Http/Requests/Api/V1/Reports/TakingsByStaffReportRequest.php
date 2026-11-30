<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Billing\Models\Payment;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * What each staff member took in the period (ADR 0050).
 */
class TakingsByStaffReportRequest extends ReportRequest
{
    /**
     * Owners, managers and accountants: the roles that see the gym's money.
     */
    public function authorize(): bool
    {
        return $this->user()->can('export', Payment::class);
    }

    /**
     * The period and branch.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->periodRules();
    }
}
