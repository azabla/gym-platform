<?php

declare(strict_types=1);

namespace App\Domains\Shared\Discount;

use App\Domains\Shared\Money\Money;

/**
 * What something is sold for, and why (ADR 0058): its list price, the price
 * paid, and when that is less, the reason and the promo code or discount
 * group that gave it. Memberships works it out; Training and Classes record
 * it, knowing codes and groups only by their ids.
 */
final readonly class SalePrice
{
    public function __construct(
        public Money $listPrice,
        public Money $price,
        public ?string $reason = null,
        public ?int $promoCodeId = null,
        public ?int $discountGroupId = null,
    ) {}

    public static function full(Money $listPrice): self
    {
        return new self($listPrice, $listPrice);
    }

    /**
     * The list price less a discount typed at the desk.
     *
     * @throws Exceptions\InvalidDiscount when it takes nothing, or too much, off
     */
    public static function typed(Money $listPrice, Discount $discount): self
    {
        return new self($listPrice, $discount->appliedTo($listPrice), $discount->reason);
    }

    public function isDiscounted(): bool
    {
        return $this->price->isLessThan($this->listPrice);
    }
}
