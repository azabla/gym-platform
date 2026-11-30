<?php

declare(strict_types=1);

namespace App\Domains\Classes\Enums;

/**
 * Where a member's place in a class stands (ADR 0055).
 */
enum ClassBookingStatus: string
{
    case Booked = 'booked';
    case Waiting = 'waiting';
    case Cancelled = 'cancelled';
    case Attended = 'attended';
    case NoShow = 'no_show';

    /**
     * The statuses that take one of the class's places.
     *
     * @return list<string>
     */
    public static function takingAPlace(): array
    {
        return [self::Booked->value, self::Attended->value, self::NoShow->value];
    }
}
