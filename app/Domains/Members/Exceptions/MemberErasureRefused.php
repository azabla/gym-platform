<?php

declare(strict_types=1);

namespace App\Domains\Members\Exceptions;

use DomainException;

/**
 * Erasing a member, or undoing it, when it can't be done (ADR 0049). The
 * field names the form field the message belongs to.
 */
final class MemberErasureRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function noReason(): self
    {
        return new self(__('Say why the member is erased.'), 'reason');
    }

    public static function alreadyRequested(): self
    {
        return new self(__('This member is already being erased.'), 'reason');
    }

    public static function owesMoney(string $amount): self
    {
        return new self(__('The member still owes :amount. Settle it first.', ['amount' => $amount]), 'reason');
    }

    public static function notRequested(): self
    {
        return new self(__('This member isn\'t being erased.'), 'reason');
    }

    public static function alreadyErased(): self
    {
        return new self(__('This member\'s details were already erased.'), 'reason');
    }
}
