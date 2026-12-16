<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use DomainException;

/**
 * Cash that can't be handed over, confirmed or cancelled as asked (ADR
 * 0070). The field names the request field the message belongs to.
 */
final class CashHandoverRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function nothingHandedOver(): self
    {
        return new self(__('Enter how much cash you handed over.'), 'amount');
    }

    public static function notTheirBranch(): self
    {
        return new self(__('Choose a branch you work at.'), 'branch_id');
    }

    public static function notSomeoneWhoReceivesCash(): self
    {
        return new self(__('Cash is handed to an owner, a manager or an accountant of the gym, not to yourself.'), 'to_staff_id');
    }

    public static function bankedNeedsAReference(): self
    {
        return new self(__('Enter the bank\'s reference for the deposit.'), 'bank_reference');
    }

    public static function notTheirsToConfirm(): self
    {
        return new self(__('Only the person it was handed to confirms it.'), 'cash_handover');
    }

    public static function alreadySettled(): self
    {
        return new self(__('This handover is already confirmed, cancelled or counted.'), 'cash_handover');
    }

    public static function noReason(): self
    {
        return new self(__('Say why it is cancelled.'), 'reason');
    }

    public static function slipTooLarge(): self
    {
        return new self(__('The slip is too large: up to 5 MB.'), 'slip');
    }

    public static function slipNotAccepted(): self
    {
        return new self(__('The slip must be a photo (JPEG, PNG or WebP) or a PDF.'), 'slip');
    }
}
