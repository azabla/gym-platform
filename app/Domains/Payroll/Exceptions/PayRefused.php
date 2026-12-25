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
}
