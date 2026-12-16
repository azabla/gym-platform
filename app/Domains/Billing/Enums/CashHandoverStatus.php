<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * Where a handover stands (ADR 0070): handed to a person and not yet
 * confirmed, confirmed by them, banked, or cancelled.
 */
enum CashHandoverStatus: string
{
    case Waiting = 'waiting';
    case Confirmed = 'confirmed';
    case Banked = 'banked';
    case Cancelled = 'cancelled';
}
