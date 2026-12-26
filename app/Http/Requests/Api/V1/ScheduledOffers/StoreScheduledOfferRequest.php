<?php

namespace App\Http\Requests\Api\V1\ScheduledOffers;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Requests\Api\V1\PromoCodes\GiveOfferRequest;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StoreScheduledOfferRequest extends GiveOfferRequest
{
    /**
     * Owners and managers schedule an offer for later (ADR 0064).
     */
    public function authorize(): Response
    {
        return Gate::inspect('create', ScheduledOffer::class);
    }

    /**
     * The offer's fields, as for giving one now, and when it goes; the
     * members chosen or a saved audience (ADR 0065), one of them.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        return [
            ...$rules,
            'member_ids' => ['required_without:audience_id', 'prohibits:audience_id', 'array', 'min:1', 'max:'.PromoCode::MOST_MEMBERS_AT_ONCE],
            'audience_id' => ['required_without:member_ids', 'integer', Rule::exists('audiences', 'id')->where('organization_id', app(CurrentOrganization::class)->id())],
            'send_at' => ['required', 'date'],
        ];
    }

    /**
     * The saved audience sent, or null for members chosen.
     */
    public function audience(): ?Audience
    {
        return $this->filled('audience_id') ? Audience::query()->withTrashed()->findOrFail($this->integer('audience_id')) : null;
    }

    public function sendAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string('send_at')->toString())->utc();
    }
}
