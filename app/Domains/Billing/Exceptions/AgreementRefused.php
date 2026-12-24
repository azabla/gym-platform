<?php

declare(strict_types=1);

namespace App\Domains\Billing\Exceptions;

use App\Domains\Shared\Money\Money;
use DomainException;

/**
 * An agreement to pay in parts that can't be made or ended as asked (ADR
 * 0077). The field names the request field the message belongs to.
 */
final class AgreementRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function saleCancelled(): self
    {
        return new self(__('This is cancelled, so nothing is owed on it.'), 'parts');
    }

    public static function nothingOwed(): self
    {
        return new self(__('Nothing is owed on this.'), 'parts');
    }

    public static function tooFewParts(): self
    {
        return new self(__('Agree at least two parts. One is enough once something is paid.'), 'parts');
    }

    public static function tooManyParts(int $most): self
    {
        return new self(__('Agree :most parts at most.', ['most' => $most]), 'parts');
    }

    public static function partWithoutAmount(): self
    {
        return new self(__('Each part needs an amount.'), 'parts');
    }

    public static function partInThePast(): self
    {
        return new self(__('A part can\'t be due before today.'), 'parts');
    }

    public static function datesOutOfOrder(): self
    {
        return new self(__('Each part is due after the one before it.'), 'parts');
    }

    public static function notWhatIsOwed(Money $parts, Money $owed): self
    {
        return new self(__('The parts add up to :parts, but :owed is owed.', ['parts' => $parts->format(), 'owed' => $owed->format()]), 'parts');
    }

    public static function deskMayNotAgree(): self
    {
        return new self(__('Only owners and managers agree parts here.'), 'parts');
    }

    public static function moreThanTheDeskMay(int $most): self
    {
        return new self(trans_choice('{1} You can agree 1 part at most. Ask an owner or manager for more.|[2,*] You can agree :count parts at most. Ask an owner or manager for more.', $most), 'parts');
    }

    public static function laterThanTheDeskMay(string $lastDay): self
    {
        return new self(__('The last part can be due on :day at the latest. Ask an owner or manager for longer.', ['day' => $lastDay]), 'parts');
    }

    public static function aPartIsLate(): self
    {
        return new self(__('A part is late, so only an owner or manager can agree new dates.'), 'parts');
    }

    public static function alreadyEnded(): self
    {
        return new self(__('This agreement has already ended.'), 'agreement');
    }

    public static function noneRunning(): self
    {
        return new self(__('No parts are agreed on this.'), 'agreement');
    }

    public static function noReason(): self
    {
        return new self(__('Say why the agreement ends.'), 'reason');
    }
}
