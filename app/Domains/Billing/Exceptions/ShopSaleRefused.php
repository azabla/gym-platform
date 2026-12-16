<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use DomainException;

/**
 * A desk shop sale, or its voiding, that the rules refuse (ADR 0073). The
 * field names the request field the message belongs to.
 */
final class ShopSaleRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function noLines(): self
    {
        return new self(__('Add at least one product.'), 'lines');
    }

    public static function notForTheDesk(): self
    {
        return new self(__('Take it in cash, Telebirr, CBE Birr or by bank transfer.'), 'method');
    }

    public static function memberArchived(): self
    {
        return new self(__('This member is archived.'), 'member_id');
    }

    public static function alreadyVoided(): self
    {
        return new self(__('This sale is already voided.'), 'sale');
    }

    public static function invoicePaid(string $invoice): self
    {
        return new self(__('Something is paid on its invoice :invoice. Void those payments first.', ['invoice' => $invoice]), 'sale');
    }

    public static function invoiceForAWalkIn(): self
    {
        return new self(__('Only a member can pay later on an invoice. Choose the member, or take the payment now.'), 'member_id');
    }
}
