<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * Why someone's approved pay goes in no bank file (ADR 0086).
 */
enum LeftOutOfBankFile: string
{
    case NoAccount = 'no_account';
    case AccountWaiting = 'account_waiting';
    case InAFile = 'in_a_file';
    case NothingToSend = 'nothing_to_send';

    public function label(): string
    {
        return match ($this) {
            self::NoAccount => 'no bank account',
            self::AccountWaiting => 'their account waits to be confirmed',
            self::InAFile => 'in a bank file already',
            self::NothingToSend => 'nothing left to send',
        };
    }
}
