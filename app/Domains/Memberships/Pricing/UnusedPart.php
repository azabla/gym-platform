<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Pricing;

use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\MembershipFreeze;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The part of a membership the member hasn't used, from today on, and what it
 * is worth of its price (ADR 0078): the share of its days left, or on a visit
 * pack the smaller of the shares of days and of visits left. Today isn't
 * used: it, and a visit made today, belong to the plan it is changed to.
 * Frozen days are never used, so they count in neither. Rounded down to a whole birr, except
 * when nothing is used, which is worth the whole price.
 */
final readonly class UnusedPart
{
    private function __construct(
        public int $days,
        public int $daysLeft,
        public ?int $visits,
        public ?int $visitsLeft,
        public Money $value,
    ) {}

    public static function of(Membership $membership, CarbonImmutable $today): self
    {
        $from = $today->max($membership->starts_on);
        $days = self::daysNotFrozen($membership, $membership->starts_on);
        $daysLeft = self::daysNotFrozen($membership, $from);
        $visits = $membership->visit_limit;
        $visitsLeft = null;
        [$left, $all] = [$daysLeft, $days];

        if ($visits !== null) {
            $timezone = Organization::query()->findOrFail($membership->organization_id)->timezone;
            $visitsLeft = max(0, $visits - app(Visits::class)->usedBefore($membership, $from, $timezone));

            if ($visitsLeft * $days < $daysLeft * $visits) {
                [$left, $all] = [$visitsLeft, $visits];
            }
        }

        return new self($days, $daysLeft, $visits, $visitsLeft, self::shareOf($membership->price, $left, $all));
    }

    /**
     * The membership's days from the given one through its last, without the
     * frozen ones.
     */
    private static function daysNotFrozen(Membership $membership, CarbonImmutable $from): int
    {
        if ($from->isAfter($membership->ends_on)) {
            return 0;
        }

        $frozen = $membership->freezes->sum(function (MembershipFreeze $freeze) use ($from): int {
            $first = $freeze->starts_on->max($from);

            return $first->isAfter($freeze->ends_on) ? 0 : (int) $first->diffInDays($freeze->ends_on) + 1;
        });

        return max(0, (int) $from->diffInDays($membership->ends_on) + 1 - (int) $frozen);
    }

    private static function shareOf(Money $price, int $left, int $all): Money
    {
        if ($all === 0 || $left === $all) {
            return $price;
        }

        $perMajor = $price->currency->minorPerMajor();

        return Money::ofMinor(intdiv(intdiv($price->minor * $left, $all), $perMajor) * $perMajor, $price->currency);
    }
}
