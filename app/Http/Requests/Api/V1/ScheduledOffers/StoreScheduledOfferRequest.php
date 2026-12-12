<?php

namespace App\Http\Requests\Api\V1\ScheduledOffers;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Http\Requests\Api\V1\PromoCodes\GiveOfferRequest;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;

class StoreScheduledOfferRequest extends GiveOfferRequest
{
    /**
     * Owners and managers schedule an offer for later (ADR 0064).
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', ScheduledOffer::class);
    }

    /**
     * The offer's fields, as for giving one now, and when it goes.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'send_at' => ['required', 'date'],
        ];
    }

    public function sendAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('send_at')->toString())->utc();
    }
}
