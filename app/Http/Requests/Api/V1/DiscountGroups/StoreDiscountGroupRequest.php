<?php

namespace App\Http\Requests\Api\V1\DiscountGroups;

use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreDiscountGroupRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): Response|bool
    {
        return Gate::inspect('create', DiscountGroup::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'bail', 'string', 'max:100', $this->nameNoOtherGroupHas()],
            'discount' => ['required', 'bail', 'string', 'max:20', $this->readableDiscount()],
            'applies_to_memberships' => ['sometimes', 'boolean'],
            'applies_to_training' => ['sometimes', 'boolean'],
            'applies_to_class_passes' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The validated details, tidied.
     *
     * @return array{name?: string, discount?: string, applies_to_memberships?: bool, applies_to_training?: bool, applies_to_class_passes?: bool}
     */
    public function groupDetails(): array
    {
        return [
            ...array_map(fn (mixed $value): string => trim((string) $value), $this->safe()->only(['name', 'discount'])),
            ...array_map(fn (mixed $value): bool => (bool) $value, $this->safe()->only(['applies_to_memberships', 'applies_to_training', 'applies_to_class_passes'])),
        ];
    }

    /**
     * Group names are unique within a gym, ignoring capitals. Archived groups don't count.
     */
    protected function nameNoOtherGroupHas(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $group = $this->route('discount_group');

            if (DiscountGroup::nameTakenBy((string) $value, $group instanceof DiscountGroup ? $group : null) !== null) {
                $fail('Another discount group of this gym already has this name.');
            }
        };
    }

    /**
     * A discount staff could type at the desk: "500" off or "10%" off.
     */
    protected function readableDiscount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                Discount::parse((string) $value, 'Discount group');
            } catch (InvalidDiscount $exception) {
                $fail($exception->getMessage());
            }
        };
    }
}
