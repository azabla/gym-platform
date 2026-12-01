<?php

declare(strict_types=1);

namespace App\Insights;

use App\Domains\Organizations\Enums\StaffRole;

/**
 * The insights owners look at (ADR 0040), and who sees each: revenue the
 * roles that see the gym's money, the others owners and managers.
 */
enum Insight: string
{
    case Revenue = 'revenue';
    case Renewals = 'renewals';
    case BusyHours = 'busy-hours';
    case Members = 'members';
    case Profit = 'profit';
    case Discounts = 'discounts';
    case OfferResults = 'offer-results';

    public function label(): string
    {
        return match ($this) {
            self::Revenue => 'Revenue by month',
            self::Profit => 'Profit by month',
            self::Discounts => 'Discounts by month',
            self::OfferResults => 'Offers and codes',
            self::Renewals => 'Renewals and churn',
            self::BusyHours => 'Busiest hours',
            self::Members => 'Members and visit packs',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Revenue => 'Money taken each month, net of refunds, by plan and by method.',
            self::Renewals => 'Memberships that ended each month: renewed within 14 days, lapsed, or still waiting.',
            self::BusyHours => 'Members let in by weekday and hour, where the gym is.',
            self::Members => 'Members with a valid membership, new members, and how fully visit packs were used.',
            self::Profit => 'Money taken less money spent each month, with spending by category.',
            self::Discounts => 'What came off list prices each month, by where it came from and what was sold.',
            self::OfferResults => 'How each offer and promo code made in the period did: codes used, what came off and the money taken.',
        };
    }

    public function isSeenBy(StaffRole $role): bool
    {
        return match ($this) {
            self::Revenue, self::Discounts, self::OfferResults => $role->seesMoney(),
            // Profit is for those who see expenses (ADR 0047).
            self::Profit => in_array($role, [StaffRole::Owner, StaffRole::Accountant, StaffRole::Manager], true),
            default => in_array($role, [StaffRole::Owner, StaffRole::Manager], true),
        };
    }
}
