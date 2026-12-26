<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * What a staff member's pay is worked out on (ADR 0080): a salary for the
 * month, or a rate for each hour they were clocked in. What a trainer earned
 * for sessions comes on top of either, or is all they are paid. None is for
 * someone who was paid here and no longer is.
 */
enum PayBasis: string
{
    case Monthly = 'monthly';
    case Hourly = 'hourly';
    case Sessions = 'sessions';
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly salary',
            self::Hourly => 'Hourly rate',
            self::Sessions => 'Sessions only',
            self::None => 'Not paid here',
        };
    }

    /**
     * Whether it comes with an amount: a salary or a rate.
     */
    public function hasAmount(): bool
    {
        return $this === self::Monthly || $this === self::Hourly;
    }
}
