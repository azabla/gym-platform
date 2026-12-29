<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What a platform admin agrees to give a gym on top of its plan (ADR 0083):
 * a feature, or so many more of what the plan limits, until a day or with no
 * end, free or for a price a month, VAT included.
 */
final readonly class ExtraTerms
{
    private function __construct(
        public ?Feature $feature,
        public ?Limit $limit,
        public ?int $howMany,
        public ?CarbonImmutable $endsOn,
        public Money $monthlyPrice,
    ) {
        if ($monthlyPrice->isNegative()) {
            throw new InvalidArgumentException('An extra is free or has a price.');
        }
    }

    public static function feature(Feature $feature, ?CarbonImmutable $endsOn = null, ?Money $monthlyPrice = null): self
    {
        return new self($feature, null, null, $endsOn, $monthlyPrice ?? Money::zero());
    }

    public static function more(Limit $limit, int $howMany, ?CarbonImmutable $endsOn = null, ?Money $monthlyPrice = null): self
    {
        if ($howMany < 1) {
            throw new InvalidArgumentException('An extra is at least one more.');
        }

        return new self(null, $limit, $howMany, $endsOn, $monthlyPrice ?? Money::zero());
    }
}
