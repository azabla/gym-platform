<?php

namespace App\Http\Requests\Api\V1\ScheduledOffers;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateScheduledOfferRequest extends FormRequest
{
    /**
     * Staff who may change the offer: owners, or the manager who scheduled it.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->scheduledOffer());
    }

    /**
     * Only the fields that are sent are validated and changed; the members
     * stay as chosen. The offer's own rules (a time in the future, a last
     * day no earlier than the day it goes) are the domain's.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'offer' => ['sometimes', 'string', 'max:60'],
            'discount' => ['sometimes', 'bail', 'string', 'max:20', $this->readableDiscount()],
            'ends_on' => ['sometimes', 'date_format:Y-m-d'],
            'covers_plans' => ['sometimes', 'boolean'],
            'covers_training' => ['sometimes', 'boolean'],
            'covers_class_passes' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            'send_at' => ['sometimes', 'date'],
        ];
    }

    /**
     * What to change, as ScheduledOffer::edit() takes it.
     *
     * @return array{offer?: string, discount?: string, ends_on?: CarbonImmutable, covers_plans?: bool, covers_training?: bool, covers_class_passes?: bool, note?: string|null, send_at?: CarbonImmutable}
     */
    public function changes(): array
    {
        $changes = [];

        foreach (['offer', 'discount'] as $field) {
            if ($this->has($field)) {
                $changes[$field] = $this->string($field)->toString();
            }
        }

        foreach (['covers_plans', 'covers_training', 'covers_class_passes'] as $field) {
            if ($this->has($field)) {
                $changes[$field] = $this->boolean($field);
            }
        }

        if ($this->has('ends_on')) {
            $changes['ends_on'] = CarbonImmutable::parse($this->string('ends_on')->toString());
        }

        if ($this->has('send_at')) {
            $changes['send_at'] = CarbonImmutable::parse($this->string('send_at')->toString())->utc();
        }

        if ($this->has('note')) {
            $changes['note'] = $this->filled('note') ? $this->string('note')->toString() : null;
        }

        return $changes;
    }

    private function scheduledOffer(): ScheduledOffer
    {
        $offer = $this->route('scheduled_offer');

        return $offer instanceof ScheduledOffer ? $offer : ScheduledOffer::query()->findOrFail((int) $offer);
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
