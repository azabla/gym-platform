<?php

declare(strict_types=1);

namespace App\Domains\Identity\Enums;

/**
 * The kind of platform admin someone is (ADR 0083). A support admin sees
 * gyms, visits them and sends an owner's invite again; everything else, such
 * as billing, plans and other admins, is a full admin's.
 */
enum PlatformRole: string
{
    case Full = 'full';
    case Support = 'support';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Full admin',
            self::Support => 'Support admin',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Full => 'Does everything: gyms, billing, plans, other admins and the log.',
            self::Support => 'Sees gyms and how they use the platform, opens support access, sends an owner\'s invite again and sees the health of the system.',
        };
    }
}
