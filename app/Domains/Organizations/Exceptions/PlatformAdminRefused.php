<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Exceptions;

use DomainException;

/**
 * Why a change to the platform's admins was refused. Read only by platform
 * admins, in English (ADR 0083).
 */
final class PlatformAdminRefused extends DomainException
{
    public static function alreadyAnAdmin(string $name): self
    {
        return new self($name.' is already a platform admin.');
    }

    public static function notAnAdmin(): self
    {
        return new self('They are no longer a platform admin.');
    }

    public static function yourself(): self
    {
        return new self('Another full admin has to change this for you.');
    }
}
