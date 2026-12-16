<?php

namespace App\Http\Requests\Api\V1\Reports;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class MoneyLogReportRequest extends ReportRequest
{
    /**
     * Owners, managers and accountants: those who read the money log (ADR 0069).
     */
    public function authorize(): bool
    {
        return $this->user()->can('export', ActivityRecord::class);
    }

    /**
     * The period and branch, and optionally a staff member, actions and
     * flagged or not.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->periodRules(),
            'staff_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'array'],
            'action.*' => [Rule::enum(ActivityAction::class)],
            'flagged' => ['nullable', 'boolean'],
        ];
    }

    public function staffId(): ?int
    {
        return $this->filled('staff_id') ? $this->integer('staff_id') : null;
    }

    /**
     * @return list<ActivityAction>
     */
    public function actions(): array
    {
        return array_values(array_map(fn (mixed $action): ActivityAction => ActivityAction::from((string) $action), (array) $this->input('action', [])));
    }

    public function flagged(): ?bool
    {
        return $this->filled('flagged') ? $this->boolean('flagged') : null;
    }
}
