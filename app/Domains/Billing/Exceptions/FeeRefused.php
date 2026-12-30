<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use App\Domains\Shared\Money\Money;
use DomainException;

/**
 * A late cancel the member hasn't agreed to pay for (ADR 0087). The field
 * names the request field the message belongs to.
 */
final class FeeRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function notAgreed(Money $fee): self
    {
        return new self(__('It is too late to cancel free. Cancelling now costs :fee.', ['fee' => $fee->format()]), 'fee');
    }
}
