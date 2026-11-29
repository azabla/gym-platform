<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Exceptions;

use DomainException;

/**
 * Support access a platform admin can't open (ADR 0048). Only admins open it,
 * in the admin panel, which is English, so the messages are not translated.
 */
final class SupportVisitRefused extends DomainException
{
    public static function notAnAdmin(): self
    {
        return new self('Only platform admins open support access.');
    }

    public static function noReason(): self
    {
        return new self('Say why you are opening the gym, so its owners know.');
    }
}
