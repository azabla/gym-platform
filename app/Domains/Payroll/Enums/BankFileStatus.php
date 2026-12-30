<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * Where a bank file stands (ADR 0086): open until the bank paid it, or until
 * it is cancelled because it was never sent.
 */
enum BankFileStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Not marked paid yet',
            self::Paid => 'Paid',
            self::Cancelled => 'Cancelled',
        };
    }
}
