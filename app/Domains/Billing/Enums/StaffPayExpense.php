<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * What of staff pay an expense was for (ADR 0080): what someone was paid for
 * a month, an advance, or what went to the authorities for everyone.
 */
enum StaffPayExpense: string
{
    case Pay = 'pay';
    case Advance = 'advance';
    case IncomeTax = 'income_tax';
    case Pension = 'pension';

    public function label(): string
    {
        return match ($this) {
            self::Pay => 'Staff pay',
            self::Advance => 'Salary advance',
            self::IncomeTax => 'Income tax',
            self::Pension => 'Pension',
        };
    }

    /**
     * The category it is spent under.
     */
    public function category(): DefaultExpenseCategory
    {
        return match ($this) {
            self::Pay, self::Advance => DefaultExpenseCategory::Salaries,
            self::IncomeTax, self::Pension => DefaultExpenseCategory::Taxes,
        };
    }
}
