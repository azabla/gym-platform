<?php

namespace App\Http\Requests\Api\V1\Me;

use App\Domains\Shared\Money\Money;
use App\Rules\ValidMoneyAmount;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Cancelling a place in a class or a training session, with the fee the
 * member agreed to when it is too late to be free (ADR 0087).
 */
class CancelForAFeeRequest extends FormRequest
{
    /**
     * Whose it is, is checked where it is looked up.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['fee' => ['nullable', new ValidMoneyAmount]];
    }

    public function fee(): ?Money
    {
        return $this->filled('fee') ? Money::of($this->string('fee')->toString()) : null;
    }
}
