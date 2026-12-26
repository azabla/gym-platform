<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Shifts\Models\ClockIn;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;

/**
 * What each staff member worked in the period (ADR 0079).
 */
class StaffHoursReportRequest extends ReportRequest
{
    /**
     * Whoever sees the rota: owners, managers and accountants.
     */
    public function authorize(): Response
    {
        return Gate::inspect('export', ClockIn::class);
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
