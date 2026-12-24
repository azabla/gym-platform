<?php

namespace App\Http\Requests\Api\V1\Memberships;

use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

/**
 * The plan to change a membership to, and its price: priced as a sale is, by
 * a promo code, the member's discount group or a typed discount. It starts
 * today, so no start date is taken (ADR 0078).
 */
class QuotePlanChangeRequest extends StoreMembershipRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('change', $this->membership());
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return Arr::except(parent::rules(), 'starts_on');
    }

    /**
     * The membership must be one that can be changed to the plan, and the
     * promo code, if one is sent, usable for it.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $refusal = $this->membership()->refusalToChangeTo($this->plan(), $this->today())
                    ?? $this->promoCodeRefusal();

                if ($refusal !== null) {
                    $validator->errors()->add($refusal->field, $refusal->getMessage());
                }
            },
        ];
    }

    /**
     * What the change comes to today.
     */
    public function quote(): PlanChange
    {
        return PlanChange::quote($this->membership(), $this->plan(), $this->discount() ?? $this->priceChoice(), $this->today());
    }

    protected function membership(): Membership
    {
        return $this->route('membership');
    }

    protected function member(): Member
    {
        return $this->membership()->member()->firstOrFail();
    }
}
