<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * Where cash out of a drawer went (ADR 0070): handed to an owner, manager or
 * accountant, or banked.
 */
enum CashHandoverKind: string
{
    case ToStaff = 'to_staff';
    case Banked = 'banked';
}
