<?php

namespace App\Http\Requests\Api\V1\Repeats;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Shared\Repeats\Repetition;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateRepeatingOfferRequest extends StoreRepeatingOfferRequest
{
    /**
     * Owners, or the manager who made it.
     */
    public function authorize(): bool
    {
        $repeating = $this->route('repeating_offer');

        return $repeating instanceof RepeatingOffer && $this->user()->can('update', $repeating);
    }

    /**
     * Only the fields sent change; the pattern's fields come together.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->repeatRules(required: false),
            ...$this->termRules(required: false),
        ];
    }

    /**
     * What to change, as RepeatingOffer::change() takes it.
     *
     * @return array{audience?: Audience, offer?: string, discount?: string, valid_days?: int, covers_plans?: bool, covers_training?: bool, covers_class_passes?: bool, note?: string|null, repetition?: Repetition}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->filled('audience_id')) {
            $changes['audience'] = Audience::query()->withTrashed()->findOrFail($this->integer('audience_id'));
        }

        foreach (['offer', 'discount'] as $field) {
            if ($this->has($field)) {
                $changes[$field] = $this->string($field)->toString();
            }
        }

        if ($this->has('valid_days')) {
            $changes['valid_days'] = $this->integer('valid_days');
        }

        foreach (['covers_plans', 'covers_training', 'covers_class_passes'] as $field) {
            if ($this->has($field)) {
                $changes[$field] = $this->boolean($field);
            }
        }

        if ($this->has('note')) {
            $changes['note'] = $this->filled('note') ? $this->string('note')->toString() : null;
        }

        if ($this->has('frequency')) {
            $changes['repetition'] = $this->repetition();
        }

        return $changes;
    }
}
