<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\PromoCodeRefused;
use App\Domains\Memberships\Models\MemberDiscount;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Discount\SalePrice;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Gate;

/**
 * The price fields of selling training or a class pass at the desk (ADR
 * 0058), and of changing a plan (ADR 0078), with the same rules as selling a membership: anyone who sells may
 * use a promo code; owners and managers may type a discount instead, never
 * both; otherwise the member pays the lowest of the list price, their
 * discount group's and the code's (Memberships' Pricing).
 */
final class SaleDiscountFields
{
    /**
     * The discount, its reason and the promo code, for the sale the form
     * describes (null until one is chosen).
     *
     * @param  Closure(Get): ?Sale  $saleOf
     * @return list<TextInput|Textarea>
     */
    public static function fields(Member $member, Closure $saleOf): array
    {
        return [
            TextInput::make('promo_code')
                ->label(__('Promo code'))
                ->visible(fn (): bool => app(Packages::class)->shows(Feature::Offers))
                ->maxLength(30)
                ->live(onBlur: true)
                ->hint(function () use ($member): ?string {
                    $group = MemberDiscount::groupFor($member, self::today());

                    return $group === null ? null : __('In the :group group', ['group' => $group->name]);
                })
                ->helperText(fn (Get $get): string => self::priceWithCode($member, $saleOf($get), (string) $get('promo_code')))
                ->rules(fn (Get $get): array => [self::usableCode($member, $saleOf($get), filled($get('discount')))]),
            TextInput::make('discount')->label(__('Discount'))
                ->helperText(__('An amount, such as 500, or a percentage, such as 10%.'))
                ->visible(fn (): bool => Gate::allows('discount', Membership::class))
                ->rules(fn (Get $get): array => [self::discountThatFitsThePrice($saleOf($get), (string) $get('discount_reason'))]),
            Textarea::make('discount_reason')->label(__('Discount reason'))
                ->visible(fn (): bool => Gate::allows('discount', Membership::class))
                ->requiredWith('discount')
                ->maxLength(500),
        ];
    }

    /**
     * What the member pays, from the form's fields: a typed discount as it
     * is, otherwise the best of their group's and the code's prices. A code
     * that can't be used halts the action with why.
     *
     * @param  array<string, mixed>  $data
     */
    public static function priceFrom(array $data, Member $member, Sale $sale, Action $action): SalePrice
    {
        $choice = self::choiceFrom($data, $member, $sale, $action);

        return $choice instanceof Discount ? SalePrice::typed($sale->listPrice, $choice) : $choice->toSalePrice();
    }

    /**
     * The same as Memberships takes it, for a plan: a typed discount, or the
     * price Pricing chose.
     *
     * @param  array<string, mixed>  $data
     */
    public static function choiceFrom(array $data, Member $member, Sale $sale, Action $action): PriceChoice|Discount
    {
        $typedCode = filled($data['promo_code'] ?? null) ? (string) $data['promo_code'] : null;
        $promoCode = $typedCode === null ? null : PromoCode::findByCode($typedCode);
        $refusal = ($typedCode !== null && $promoCode === null ? PromoCodeRefused::unknown() : null)
            ?? $promoCode?->refusalToUse($member, $sale, self::today());

        if ($refusal !== null) {
            Refusals::halt($action, $refusal);
        }

        if ($promoCode === null && filled($data['discount'] ?? null) && Gate::allows('discount', Membership::class)) {
            return Discount::parse((string) $data['discount'], (string) ($data['discount_reason'] ?? ''), $sale->listPrice->currency);
        }

        return Pricing::bestFor($member, $sale, self::today(), $promoCode);
    }

    /**
     * The price while the form is still being filled in, for a preview: a
     * code or discount that can't be used yet is left out.
     */
    public static function choiceSoFar(Member $member, Sale $sale, string $typedCode, string $typedDiscount, string $reason): PriceChoice|Discount
    {
        $promoCode = trim($typedCode) === '' ? null : PromoCode::findByCode($typedCode);

        if ($promoCode === null && trim($typedDiscount) !== '' && Gate::allows('discount', Membership::class)) {
            try {
                // A reason is asked for when the form is sent, so the preview doesn't wait for it.
                $discount = Discount::parse($typedDiscount, trim($reason) === '' ? '-' : $reason, $sale->listPrice->currency);
                $discount->appliedTo($sale->listPrice);

                return $discount;
            } catch (InvalidDiscount) {
                // The field says why below it.
            }
        }

        return Pricing::bestFor($member, $sale, self::today(), $promoCode?->refusalToUse($member, $sale, self::today()) === null ? $promoCode : null);
    }

    /**
     * What the member will pay without a typed discount, and why, or how to
     * use a code.
     */
    private static function priceWithCode(Member $member, ?Sale $sale, string $typed): string
    {
        $hint = __('A code the gym shares, such as NEWYEAR. Any staff member who sells can use one.');

        if ($sale === null) {
            return $hint;
        }

        $promoCode = trim($typed) === '' ? null : PromoCode::findByCode($typed);
        $usableCode = $promoCode !== null && $promoCode->refusalToUse($member, $sale, self::today()) === null ? $promoCode : null;
        $choice = Pricing::bestFor($member, $sale, self::today(), $usableCode);

        return match (true) {
            $choice->promoCode !== null => __('With :code: :price instead of :list.', ['code' => $choice->promoCode->code, 'price' => $choice->price->format(), 'list' => $sale->listPrice->format()]),
            $choice->discountGroup !== null => __(':group group: :price instead of :list.', ['group' => $choice->discountGroup->name, 'price' => $choice->price->format(), 'list' => $sale->listPrice->format()]),
            default => $hint,
        };
    }

    private static function usableCode(Member $member, ?Sale $sale, bool $withADiscount): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($member, $sale, $withADiscount): void {
            if ($sale === null || ! is_string($value) || trim($value) === '') {
                return;
            }

            if ($withADiscount) {
                $fail(__('Use a promo code or a discount, not both.'));

                return;
            }

            $promoCode = PromoCode::findByCode($value);
            $refusal = $promoCode === null ? PromoCodeRefused::unknown() : $promoCode->refusalToUse($member, $sale, self::today());

            if ($refusal !== null) {
                $fail($refusal->getMessage());
            }
        };
    }

    private static function discountThatFitsThePrice(?Sale $sale, string $reason): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($sale, $reason): void {
            if ($sale === null || ! is_string($value) || $value === '') {
                return;
            }

            try {
                Discount::parse($value, $reason, $sale->listPrice->currency)->appliedTo($sale->listPrice);
            } catch (InvalidDiscount $exception) {
                $fail(__($exception->text, $exception->values));
            }
        };
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
