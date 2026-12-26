<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

/**
 * What a platform plan may limit the number of (ADR 0081). Members count
 * while their membership runs; branches and staff until they are archived.
 */
enum Limit: string
{
    case Members = 'members';
    case Branches = 'branches';
    case Staff = 'staff';

    public function label(): string
    {
        return match ($this) {
            self::Members => 'Members with a running membership',
            self::Branches => 'Branches',
            self::Staff => 'Staff',
        };
    }

    public function shortLabel(): string
    {
        return $this === self::Members ? 'Members' : $this->label();
    }
}
