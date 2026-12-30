<?php

namespace App\Http\Requests\Api\V1\Organizations;

use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Language\Language;
use App\Domains\Shifts\Models\ShiftSettings;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            'message_language' => [Rule::requiredIf(! $this->hasAny(['refer_a_friend', 'pay_in_parts', 'shifts', 'rules', 'hidden_features'])), Rule::enum(Language::class)],
            'refer_a_friend' => ['sometimes', 'required', 'array:reward,welcome'],
            'refer_a_friend.reward' => ['nullable', 'string', 'max:20', $this->discountThatCanBeRead()],
            'refer_a_friend.welcome' => ['nullable', 'string', 'max:20', $this->discountThatCanBeRead()],
            'pay_in_parts' => ['sometimes', 'required', 'array:most_parts,most_days'],
            'pay_in_parts.most_parts' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.PaymentAgreement::MOST_PARTS],
            'pay_in_parts.most_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.AgreementLimits::HIGHEST_MOST_DAYS],
            'shifts' => ['sometimes', 'required', 'array:late_after_minutes'],
            'shifts.late_after_minutes' => ['required_with:shifts', 'integer', 'min:0', 'max:'.ShiftSettings::MOST_LATE_AFTER_MINUTES],
            'rules' => ['sometimes', 'required', 'array:'.implode(',', array_column(GymRule::cases(), 'value'))],
            'hidden_features' => ['sometimes', 'array', 'list'],
            'hidden_features.*' => [Rule::enum(Feature::class)],
        ];
    }

    /**
     * What each of the gym's numbers may be is in GymRule.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('rules') || ! $this->has('rules')) {
                    return;
                }

                foreach (GymRules::of(app(CurrentOrganization::class)->get())->problemsWith(GymRule::read((array) $this->input('rules'))) as $name => $problem) {
                    $validator->errors()->add("rules.{$name}", $problem);
                }
            },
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
