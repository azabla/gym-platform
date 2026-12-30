<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * Where a staff member's bank account stands (ADR 0086): waiting for an owner
 * to confirm it, in use, or refused, which stays until they enter another.
 */
enum PayAccountStatus: string
{
    case Waiting = 'waiting';
    case InUse = 'in_use';
    case Refused = 'refused';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting to be confirmed',
            self::InUse => 'In use',
            self::Refused => 'Refused',
        };
    }
}
