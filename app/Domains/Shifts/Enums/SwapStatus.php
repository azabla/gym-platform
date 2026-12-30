<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Enums;

/**
 * Where a swap of shifts stands (ADR 0085): the colleague agrees first, then
 * an owner or manager approves. Lapsed is worked out, never stored: the
 * shift started, moved or went before it was settled.
 */
enum SwapStatus: string
{
    case Asked = 'asked';
    case Accepted = 'accepted';
    case Approved = 'approved';
    case Declined = 'declined';
    case Refused = 'refused';
    case Withdrawn = 'withdrawn';
    case Lapsed = 'lapsed';

    /** Those still waiting for someone. */
    public const OPEN = [self::Asked, self::Accepted];

    public function label(): string
    {
        return match ($this) {
            self::Asked => 'Waiting for the colleague',
            self::Accepted => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Declined => 'Declined',
            self::Refused => 'Refused',
            self::Withdrawn => 'Taken back',
            self::Lapsed => 'Ended: the shift started or changed',
        };
    }
}
