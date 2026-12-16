<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use DomainException;

/**
 * An invoice that can't be raised or cancelled as asked (ADR 0071). The
 * field names the request field the message belongs to.
 */
final class InvoiceRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function noLines(): self
    {
        return new self(__('Add at least one line.'), 'lines');
    }

    public static function lineWithoutDescription(): self
    {
        return new self(__('Say what each line is for.'), 'lines');
    }

    public static function lineQuantity(): self
    {
        return new self(__('Each line\'s quantity is from 1 to 99.'), 'lines');
    }

    public static function lineWithoutPrice(): self
    {
        return new self(__('Each line needs a price.'), 'lines');
    }

    public static function notTheirBranch(): self
    {
        return new self(__('Choose a branch you work at.'), 'branch_id');
    }

    public static function dueBeforeIssued(): self
    {
        return new self(__('The due date can\'t be before today.'), 'due_on');
    }

    public static function memberArchived(): self
    {
        return new self(__('This member is archived.'), 'member_id');
    }

    public static function somethingPaid(): self
    {
        return new self(__('Something is paid on this invoice. Void the payments first.'), 'invoice');
    }

    public static function alreadyCancelled(): self
    {
        return new self(__('This invoice is already cancelled.'), 'invoice');
    }

    public static function noReason(): self
    {
        return new self(__('Say why the invoice is cancelled.'), 'reason');
    }

    public static function voidTheSale(string $sale): self
    {
        return new self(__('This invoice is for shop sale :sale. Void the sale instead, so its stock goes back.', ['sale' => $sale]), 'invoice');
    }
}
