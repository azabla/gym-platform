<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Members\Models\Member;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The friends members sent, recorded in the period (ADR 0076).
 */
class ReferralsReportRequest extends ReportRequest
{
    /**
     * Owners and managers, as with members.
     */
    public function authorize(): bool
    {
        return $this->user()->can('export', Member::class);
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
