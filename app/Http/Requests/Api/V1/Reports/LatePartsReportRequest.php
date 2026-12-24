<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Billing\Models\Payment;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Every sale with an agreed part late, as of today (ADR 0077).
 */
class LatePartsReportRequest extends ReportRequest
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
