<?php

declare(strict_types=1);

namespace App\Domains\Training\Enums;

/**
 * Where a training pack stands on a given day (ADR 0052). Worked out from its
 * dates, its sessions and its cancellation each time, never stored.
 */
enum TrainingPackStatus: string
{
    case Upcoming = 'upcoming';
    case Active = 'active';
    case UsedUp = 'used_up';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'Upcoming',
            self::Active => 'Active',
            self::UsedUp => 'Used up',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
        };
    }

    /**
     * Whether sessions can still be booked on the pack.
     */
    public function canBook(): bool
    {
        return in_array($this, [self::Upcoming, self::Active], true);
    }
}
