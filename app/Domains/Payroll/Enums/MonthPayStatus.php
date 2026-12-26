<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * Where someone's pay for a month stands (ADR 0080): being prepared, sent to
 * the owners to approve, approved, with its amounts fixed, or paid.
 */
enum MonthPayStatus: string
{
    case Preparing = 'preparing';
    case Waiting = 'waiting';
    case Approved = 'approved';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Preparing => 'Preparing',
            self::Waiting => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Paid => 'Paid',
        };
    }
}
