<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * Where a lead stands (ADR 0075): just added, spoken to, on a free trial,
 * joined (bought a plan that isn't a trial) or lost. Joined and lost leads
 * are closed; the others are open, one a phone.
 */
enum LeadStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Trial = 'trial';
    case Joined = 'joined';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Contacted => 'Contacted',
            self::Trial => 'On trial',
            self::Joined => 'Joined',
            self::Lost => 'Lost',
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Joined, self::Lost], true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Contacted, self::Trial];
    }
}
