<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Every product sold at the desk shop in the period, one row a line, with cost and margin (ADR 0073).
 */
class ShopSalesReportRequest extends ReportRequest
{
    /**
     * Owners, managers and accountants: the roles that see the gym's money.
     */
    public function authorize(): bool
    {
        app(Packages::class)->requireToShow(Feature::Shop);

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
