<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Banks;

use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Shared\Money\Money;

/**
 * Approved pay that can be sent through one bank (ADR 0086), and to which
 * account of each person.
 */
final readonly class PayForOneBank
{
    /**
     * @param  non-empty-list<array{pay: MonthPay, account: PayAccount, amount: Money}>  $transfers  by name
     */
    public function __construct(public array $transfers) {}

    /**
     * The bank's name in the reader's language.
     */
    public function bankName(): string
    {
        return $this->transfers[0]['account']->bankName();
    }

    public function total(): Money
    {
        return array_reduce($this->transfers, fn (Money $sum, array $transfer): Money => $sum->add($transfer['amount']), Money::zero());
    }
}
