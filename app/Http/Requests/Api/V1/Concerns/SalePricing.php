<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\PromoCodeRefused;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Discount\SalePrice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The price of training or a class pass sold through the staff API (ADR
 * 0058), with the rules of a membership sale: an optional promo_code, or a
 * discount with its discount_reason from owners and managers, never both;
 * otherwise the best of the member's group's price and the list price.
 */
final class SalePricing
{
    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'promo_code' => ['nullable', 'string', 'max:30', 'prohibits:discount'],
            'discount' => ['nullable', 'string', 'max:20'],
            'discount_reason' => ['nullable', 'string', 'max:500', 'required_with:discount'],
        ];
    }

    /**
     * @throws ValidationException naming the field that can't be used
     */
    public static function priceFor(Request $request, Member $member, Sale $sale): SalePrice
    {
        $today = app(CurrentOrganization::class)->get()->today();

        if ($request->filled('discount')) {
            if (Gate::denies('discount', Membership::class)) {
                throw ValidationException::withMessages(['discount' => 'Only owners and managers can give a discount.']);
            }

            try {
                return SalePrice::typed($sale->listPrice, Discount::parse($request->string('discount')->toString(), $request->string('discount_reason')->toString(), $sale->listPrice->currency));
            } catch (InvalidDiscount $exception) {
                throw ValidationException::withMessages(['discount' => $exception->getMessage()]);
            }
        }

        $promoCode = $request->filled('promo_code') ? PromoCode::findByCode($request->string('promo_code')->toString()) : null;
        $refusal = ($request->filled('promo_code') && $promoCode === null ? PromoCodeRefused::unknown() : null)
            ?? $promoCode?->refusalToUse($member, $sale, $today);

        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal->field => $refusal->getMessage()]);
        }

        return Pricing::bestFor($member, $sale, $today, $promoCode)->toSalePrice();
    }
}
