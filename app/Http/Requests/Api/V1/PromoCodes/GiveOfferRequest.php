<?php

namespace App\Http\Requests\Api\V1\PromoCodes;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Gate;

class GiveOfferRequest extends GivePromoCodeRequest
{
    /**
     * Owners and managers give an offer to many members (ADR 0062); members
     * at branches they don't work at are skipped.
     */
    public function authorize(): Response|bool
    {
        return Gate::inspect('create', PromoCode::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'offer' => ['required', 'string', 'max:60'],
            'member_ids' => ['required', 'array', 'min:1', 'max:'.PromoCode::MOST_MEMBERS_AT_ONCE],
            'member_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * The gym's members among those sent; others are left out.
     *
     * @return list<Member>
     */
    public function members(): array
    {
        return array_values(Member::query()->whereKey(array_map('intval', (array) $this->input('member_ids', [])))->orderBy('id')->get()->all());
    }
}
