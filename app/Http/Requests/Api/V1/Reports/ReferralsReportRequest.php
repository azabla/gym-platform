<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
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
        app(Packages::class)->requireToShow(Feature::Offers);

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
