<?php

namespace App\Http\Requests\Api\V1\Branches;

use App\Domains\Organizations\Models\Branch;
use App\Rules\ValidMoneyAmount;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateBranchRequest extends StoreBranchRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->branch())
            && (! $this->has('cash_float') || $this->user()->can('setCashFloat', $this->branch()));
    }

    /**
     * Only the fields that are sent are validated and changed.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'code' => ['sometimes', 'bail', 'string', 'regex:'.Branch::CODE_PATTERN, $this->codeNoOtherBranchHas()],
            'address' => ['nullable', 'string', 'max:255'],
            'cash_float' => ['sometimes', 'required', new ValidMoneyAmount],
        ];
    }

    private function branch(): Branch
    {
        return $this->route('branch');
    }
}
