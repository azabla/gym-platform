<?php

namespace App\Http\Requests\Api\V1\Organizations;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Language\Language;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrganizationSettingsRequest extends FormRequest
{
    /**
     * Owners change the gym's settings.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', app(CurrentOrganization::class)->get());
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'message_language' => ['required_without:refer_a_friend', Rule::enum(Language::class)],
            'refer_a_friend' => ['sometimes', 'required', 'array:reward,welcome'],
            'refer_a_friend.reward' => ['nullable', 'string', 'max:20', $this->discountThatCanBeRead()],
            'refer_a_friend.welcome' => ['nullable', 'string', 'max:20', $this->discountThatCanBeRead()],
        ];
    }

    private function discountThatCanBeRead(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                Discount::parse(trim((string) $value), '');
            } catch (InvalidDiscount $exception) {
                $fail($exception->getMessage());
            }
        };
    }
}
