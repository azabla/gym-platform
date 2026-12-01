<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Pricing;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\MemberDiscount;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Carbon\CarbonImmutable;

/**
 * What a member pays today for a plan, training or a class pass (ADR 0058):
 * its list price, their discount group's price (when the group applies to
 * that kind), or a promo code's, whichever is lowest, never two together.
 * A tie goes to the group, which leaves the code unused. A group that takes
 * more off than it costs doesn't apply to it. The code must already be one
 * the member may use (PromoCode::refusalToUse). See ADR 0032.
 */
final class Pricing
{
    public static function bestFor(Member $member, Plan|Sale $sold, CarbonImmutable $today, ?PromoCode $promoCode = null): PriceChoice
    {
        $sale = $sold instanceof Plan ? Sale::ofPlan($sold) : $sold;
        $choice = PriceChoice::full($sale->listPrice);
        $group = MemberDiscount::groupFor($member, $today);

        if ($group !== null && $group->appliesTo($sale->kind)) {
            try {
                $choice = PriceChoice::withGroup($sale->listPrice, $group->discount()->appliedTo($sale->listPrice), $group);
            } catch (InvalidDiscount) {
                // The group takes more off than this costs, so it doesn't apply to it.
            }
        }

        $codePrice = $promoCode?->priceIfFor($sale);

        if ($promoCode !== null && $codePrice !== null && $codePrice->isLessThan($choice->price)) {
            $choice = PriceChoice::withCode($sale->listPrice, $codePrice, $promoCode);
        }

        return $choice;
    }
}
