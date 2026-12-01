<?php

declare(strict_types=1);

namespace App\Domains\Classes\Enums;

/**
 * Where a class pass stands on a given day (ADR 0057). Worked out from its
 * dates, its classes and its cancellation each time, never stored.
 */
enum ClassPassStatus: string
{
    case Active = 'active';
    case UsedUp = 'used_up';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::UsedUp => 'Used up',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
        };
    }
}
