<?php

namespace App\Http\Requests\Api\V1\Audiences;

use App\Domains\Members\Models\Audience;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateAudienceRequest extends StoreAudienceRequest
{
    /**
     * Owners, or the manager who saved it.
     */
    public function authorize(): bool
    {
        $audience = $this->route('audience');

        return $audience instanceof Audience && $this->user()->can('update', $audience);
    }

    /**
     * Only the fields sent are changed; rules sent replace the old ones.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:60'],
            ...$this->rulesRules(required: false),
        ];
    }
}
