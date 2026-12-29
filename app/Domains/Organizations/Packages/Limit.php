<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

/**
 * What a platform plan may limit the number of (ADR 0081). Members count
 * while their membership runs; branches and staff until they are archived;
 * SMS as they are sent, starting again each month (ADR 0084).
 */
enum Limit: string
{
    case Members = 'members';
    case Branches = 'branches';
    case Staff = 'staff';
    case Sms = 'sms';

    public function label(): string
    {
        return match ($this) {
            self::Members => 'Members with a running membership',
            self::Branches => 'Branches',
            self::Staff => 'Staff',
            self::Sms => 'SMS a month',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Members => 'Members',
            self::Sms => 'SMS',
            default => $this->label(),
        };
    }

    /**
     * Whether it starts again each month, rather than being what the gym has.
     */
    public function isMonthly(): bool
    {
        return $this === self::Sms;
    }
}
