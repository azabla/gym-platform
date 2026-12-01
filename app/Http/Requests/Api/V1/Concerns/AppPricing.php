<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\PromoCodeRefused;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Prices in the members app for training and class passes (ADR 0058), as
 * plans have them (ADR 0030, 0032): a promo code the member may use today,
 * and for each thing on sale its price with the code and what the member
 * pays through their discount group or the code.
 */
final class AppPricing
{
    /**
     * The promo code sent with ?promo_code= or in the body, if any.
     *
     * @throws PromoCodeRefused when it doesn't exist or the member can't use it today
     */
    public static function codeFrom(Request $request, Member $member, CarbonImmutable $today): ?PromoCode
    {
        if (! $request->filled('promo_code')) {
            return null;
        }

        $promoCode = PromoCode::findByCode($request->string('promo_code')->toString()) ?? throw PromoCodeRefused::unknown();
        $refusal = $promoCode->refusalFor($member, $today);

        if ($refusal !== null) {
            throw $refusal;
        }

        return $promoCode;
    }

    /**
     * price_with_code, your_price and your_discount for one thing on sale.
     *
     * @return array{price_with_code: Money|null, your_price: Money|null, your_discount: array{source: string, name: string}|null}
     */
    public static function fieldsFor(Member $member, Sale $sale, CarbonImmutable $today, ?PromoCode $promoCode): array
    {
        $choice = Pricing::bestFor($member, $sale, $today, $promoCode);

        return [
            'price_with_code' => $promoCode?->priceIfFor($sale),
            'your_price' => $choice->isDiscounted() ? $choice->price : null,
            'your_discount' => match (true) {
                $choice->promoCode !== null => ['source' => 'promo_code', 'name' => $choice->promoCode->code],
                $choice->discountGroup !== null => ['source' => 'discount_group', 'name' => $choice->discountGroup->name],
                default => null,
            },
        ];
    }

    /**
     * What the member pays to buy it in the app: the best of their group's
     * and the code's prices.
     *
     * @throws PromoCodeRefused when the code isn't for it, or takes too much off
     */
    public static function choiceFor(Member $member, Sale $sale, CarbonImmutable $today, ?PromoCode $promoCode): PriceChoice
    {
        $refusal = $promoCode?->refusalToUse($member, $sale, $today);

        if ($refusal !== null) {
            throw $refusal;
        }

        return Pricing::bestFor($member, $sale, $today, $promoCode);
    }
}
