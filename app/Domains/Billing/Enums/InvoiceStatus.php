<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * Where an invoice stands with its money (ADR 0071). Worked out from its
 * payments and its cancellation each time, never stored.
 */
enum InvoiceStatus: string
{
    case Open = 'open';
    case PartPaid = 'part_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    /**
     * Whether something is still owed on it.
     */
    public function isOwing(): bool
    {
        return $this === self::Open || $this === self::PartPaid;
    }

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Not paid',
            self::PartPaid => 'Part paid',
            self::Paid => 'Paid',
            self::Cancelled => 'Cancelled',
        };
    }
}
