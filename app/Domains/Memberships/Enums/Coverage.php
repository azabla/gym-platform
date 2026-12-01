<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * What of a kind of sale a promo code covers (ADR 0058): none of it, all of
 * it, or chosen ones.
 */
enum Coverage: string
{
    case None = 'none';
    case All = 'all';
    case Chosen = 'chosen';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::All => 'All',
            self::Chosen => 'Chosen ones',
        };
    }
}
