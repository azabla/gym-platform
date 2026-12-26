<?php

namespace App\Http\Requests\Api\V1\Repeats;

use App\Domains\Memberships\Models\RepeatingOffer;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreRepeatingOfferRequest extends FormRequest
{
    use RepeatRules;

    /**
     * Owners and managers make offers repeat (ADR 0066).
     */
    public function authorize(): Response|bool
    {
        return Gate::inspect('create', RepeatingOffer::class);
    }

    /**
     * The audience, the offer's terms and when it repeats.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->repeatRules(required: true),
            ...$this->termRules(required: true),
        ];
    }

    /**
     * @return array<string, array<mixed>>
     */
    protected function termRules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'offer' => [$presence, 'string', 'max:60'],
            'discount' => [$presence, 'string', 'max:20'],
            'valid_days' => ['sometimes', 'integer', 'min:1', 'max:'.RepeatingOffer::MOST_VALID_DAYS],
            'covers_plans' => ['sometimes', 'boolean'],
            'covers_training' => ['sometimes', 'boolean'],
            'covers_class_passes' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }
}
