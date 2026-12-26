<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Memberships\Models\Lead;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;

/**
 * The leads added in the period, with where they stand and how long they took to join (ADR 0075).
 */
class LeadsReportRequest extends ReportRequest
{
    /**
     * Owners and managers, as with members.
     */
    public function authorize(): Response
    {
        return Gate::inspect('export', Lead::class);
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
