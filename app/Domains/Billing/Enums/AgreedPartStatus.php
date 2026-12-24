<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * Where one agreed part stands (ADR 0077): paid, late from the day after its
 * date, due today, still to come, or no longer agreed.
 */
enum AgreedPartStatus: string
{
    case Paid = 'paid';
    case Late = 'late';
    case DueToday = 'due_today';
    case Upcoming = 'upcoming';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Paid => 'Paid',
            self::Late => 'Late',
            self::DueToday => 'Due today',
            self::Upcoming => 'Not due yet',
            self::Ended => 'Ended',
        };
    }
}
