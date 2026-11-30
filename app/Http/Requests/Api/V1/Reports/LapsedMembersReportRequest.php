<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Members\Models\Member;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Members to win back, as of today (ADR 0050).
 */
class LapsedMembersReportRequest extends ReportRequest
{
    /**
     * Owners and managers: the file has members' phone numbers.
     */
    public function authorize(): bool
    {
        return $this->user()->can('export', Member::class);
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
