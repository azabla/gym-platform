<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Exceptions;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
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

    /**
     * Hours are counted from clocking in, which the gym's platform plan
     * leaves out (ADR 0081).
     */
    public static function noHoursWithoutShifts(): self
    {
        return new self(app(Packages::class)->isHidden(Feature::Shifts)
            ? __('Paying by the hour needs staff shifts, which the gym switched off.')
            : __('Paying by the hour needs staff shifts, which the gym\'s platform plan doesn\'t include.'), 'basis');
    }

    /**
     * Staff pay isn't in the gym's platform plan any more (ADR 0081).
     */
    public static function notInPackage(): self
    {
        return new self(app(Packages::class)->isHidden(Feature::StaffPay)
            ? __('The gym switched off staff pay. Months from before can still be approved and paid.')
            : __('The gym\'s platform plan no longer includes staff pay. Months from before can still be approved and paid.'), 'month');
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

    public static function noName(): self
    {
        return new self(__('Say what it is for.'), 'name');
    }

    public static function untaxedMoreThanTheAmount(): self
    {
        return new self(__('The untaxed part can\'t be more than the amount.'), 'untaxed');
    }

    public static function endsBeforeItStarts(): self
    {
        return new self(__('Its last month can\'t be before its first.'), 'last_month');
    }

    public static function notRunningThen(): self
    {
        return new self(__('It doesn\'t count in that month.'), 'month');
    }

    public static function noBankName(): self
    {
        return new self(__('Type the bank\'s name.'), 'other_bank');
    }

    public static function noHolderName(): self
    {
        return new self(__('Type the name on the account.'), 'holder_name');
    }

    public static function notAnAccountNumber(int $fewest, int $most): self
    {
        return new self(__('An account number has :fewest to :most digits and nothing else.', ['fewest' => $fewest, 'most' => $most]), 'number');
    }

    public static function accountAlreadyInUse(): self
    {
        return new self(__('Their pay goes to this account already.'), 'number');
    }

    public static function accountChanged(): self
    {
        return new self(__('This account no longer waits: it was changed or answered since. Look again.'), 'account');
    }

    public static function nobodyForABankFile(): self
    {
        return new self(__('Nobody\'s approved pay can go in a bank file now.'), 'month');
    }

    public static function inABankFile(): self
    {
        return new self(__('This pay is in a bank file. Mark the file paid, or cancel it if it wasn\'t sent.'), 'month');
    }

    public static function everyTransferFailed(): self
    {
        return new self(__('Nobody is ticked. If the bank paid nobody, cancel the file instead.'), 'paid');
    }

    public static function bankFileOver(): self
    {
        return new self(__('This bank file is already marked paid or cancelled.'), 'bank_file');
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

    public static function notApprovedYet(): self
    {
        return new self(__('This pay isn\'t approved yet. An owner approves it first.'), 'month');
    }

    public static function alreadyPaid(): self
    {
        return new self(__('This pay is already marked paid.'), 'month');
    }

    public static function notPaidYet(): self
    {
        return new self(__('This pay isn\'t marked paid.'), 'month');
    }

    public static function paidInTheFuture(): self
    {
        return new self(__('The day it was paid can\'t be after today.'), 'paid_on');
    }

    public static function methodNotForPay(): self
    {
        return new self(__('Choose cash, Telebirr, CBE Birr or a bank transfer.'), 'method');
    }

    public static function notPaidHereNow(): self
    {
        return new self(__('This person isn\'t paid here now. Set their pay first.'), 'staff_id');
    }

    public static function tooManyMonths(int $most): self
    {
        return new self(__('An advance is taken back over 1 to :most months.', ['most' => $most]), 'months');
    }

    public static function moreThanTheAdvance(string $left): self
    {
        return new self(__('Only :left of their advances is left to take back.', ['left' => $left]), 'amount');
    }

    public static function advanceAlreadyCancelled(): self
    {
        return new self(__('This advance is already cancelled.'), 'advance');
    }

    public static function advanceTakenBack(): self
    {
        return new self(__('Some of this advance was taken back from their pay already, so it can\'t be cancelled.'), 'advance');
    }

    public static function nothingLeftToPayOver(): self
    {
        return new self(__('Nothing is left to pay over for this month.'), 'month');
    }

    public static function alreadyUndone(): self
    {
        return new self(__('This is already undone.'), 'payment');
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
