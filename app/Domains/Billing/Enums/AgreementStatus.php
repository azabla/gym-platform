<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * Where an agreement to pay in parts stands (ADR 0077). Worked out from the
 * payments and the gym's date each time, never stored. An ended one was
 * replaced or ended by staff, or its sale was cancelled.
 */
enum AgreementStatus: string
{
    case Late = 'late';
    case OnTime = 'on_time';
    case Paid = 'paid';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Late => 'Late',
            self::OnTime => 'On time',
            self::Paid => 'Paid',
            self::Ended => 'Ended',
        };
    }
}
