<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Exceptions;

use DomainException;

/**
 * Something staff pay doesn't allow (ADR 0080). The checks on the Payroll
 * models decide, so the API and the staff panel refuse the same things. The
 * field names the request field the message belongs to.
 */
final class PayRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function staffArchived(): self
    {
        return new self(__('This staff member is archived.'), 'staff_id');
    }

    public static function amountNeeded(): self
    {
        return new self(__('Enter the salary or the hourly rate.'), 'amount');
    }

    public static function changesOnTheFirst(): self
    {
        return new self(__('Someone already paid here changes pay on the first day of a month.'), 'starts_on');
    }

    public static function startsTooEarly(string $earliest): self
    {
        return new self(__('Pay can start on :day at the earliest.', ['day' => $earliest]), 'starts_on');
    }

    public static function startsTooLate(string $latest): self
    {
        return new self(__('Pay can start on :day at the latest.', ['day' => $latest]), 'starts_on');
    }

    public static function notPaidHereYet(): self
    {
        return new self(__('This person isn\'t paid here yet, so there is nothing to stop.'), 'basis');
    }

    public static function monthsApproved(): self
    {
        return new self(__('A month this would change is approved already. Start from a later one, or have it sent back first.'), 'starts_on');
    }

    public static function notPaidHere(): self
    {
        return new self(__('This person isn\'t paid here that month. Set their pay first.'), 'staff_id');
    }

    public static function monthNotStarted(): self
    {
        return new self(__('This month hasn\'t started yet.'), 'month');
    }

    public static function alreadyApproved(): self
    {
        return new self(__('This pay is approved, so it can\'t change. An owner can send it back.'), 'month');
    }

    public static function notSentYet(): self
    {
        return new self(__('This pay is still being prepared.'), 'month');
    }

    public static function nothingSuggested(): self
    {
        return new self(__('Nothing is suggested for this any more.'), 'kind');
    }

    public static function amountNotAboveZero(): self
    {
        return new self(__('Enter an amount above zero.'), 'amount');
    }

    public static function noReason(): self
    {
        return new self(__('Say why.'), 'reason');
    }

    public static function nothingToPay(): self
    {
        return new self(__('There is nothing to pay for this month.'), 'net');
    }

    public static function takesOffMoreThanThePay(): self
    {
        return new self(__('More is taken off than the pay comes to. Leave some of it for next month.'), 'net');
    }

    public static function needsTheirWrittenWord(): self
    {
        return new self(__('The gym takes more than a third of the pay off. That needs the person\'s agreement in writing.'), 'agreed_in_writing');
    }

    public static function changedSinceSeen(string $net): self
    {
        return new self(__('The pay changed while you looked at it: it is now :net. Check it again.', ['net' => $net]), 'net');
    }
}
