<?php

namespace App\Http\Requests\Api\V1\PromoCodes;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class GivePromoCodeRequest extends FormRequest
{
    /**
     * Owners and managers at the member's home branch give them a code (ADR 0061).
     */
    public function authorize(): Response|bool
    {
        $member = $this->route('member');

        return $member instanceof Member ? Gate::inspect('giveTo', [PromoCode::class, $member]) : false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'discount' => ['required', 'bail', 'string', 'max:20', $this->readableDiscount()],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.app(CurrentOrganization::class)->get()->today()->toDateString()],
            'covers_plans' => ['sometimes', 'boolean'],
            'covers_training' => ['sometimes', 'boolean'],
            'covers_class_passes' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:200'],
            'offer' => ['nullable', 'string', 'max:60'],
        ];
    }

    /**
     * Get the custom messages for the validator's rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ends_on.after_or_equal' => 'The last day can\'t be in the past.',
        ];
    }

    /**
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [
            function ($validator): void {
                if (! $this->boolean('covers_plans', true) && ! $this->boolean('covers_training', true) && ! $this->boolean('covers_class_passes', true)) {
                    $validator->errors()->add('covers_plans', 'Choose at least one thing the code covers.');
                }
            },
        ];
    }

    public function endsOn(): ?CarbonImmutable
    {
        return $this->filled('ends_on') ? CarbonImmutable::parse($this->string('ends_on')->toString()) : null;
    }

    private function readableDiscount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                Discount::parse(trim((string) $value), 'Promo code');
            } catch (InvalidDiscount $exception) {
                $fail($exception->getMessage());
            }
        };
    }
}
