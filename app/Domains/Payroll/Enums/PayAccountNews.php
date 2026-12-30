<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * What happened to a staff member's bank account (ADR 0086).
 */
enum PayAccountNews: string
{
    // Someone entered it, and it waits for an owner.
    case Entered = 'entered';
    // An owner entered it, so it is in use at once.
    case Set = 'set';
    case Confirmed = 'confirmed';
    case Refused = 'refused';
    case Removed = 'removed';
}
