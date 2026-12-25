<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Statutory;

use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What goes to the private employees' pension fund each month (ADR 0080): a
 * part taken from the person's pay, and a part the gym adds. Both are a
 * percentage of what they earned in their normal hours. Kept by the month
 * they start, like the tax bands.
 */
final class Pension
{
    /**
     * Each table, by its first month: the person's percentage and the gym's.
     */
    private const PERCENTAGES = [
        // Private Organization Employees' Pension Proclamation No. 1268/2022.
        '2022-03' => ['person' => 7, 'gym' => 11],
    ];

    /**
     * @return array{person: Money, gym: Money}
     */
    public static function on(Money $normalPay, CarbonImmutable $month): array
    {
        $percentages = self::percentages($month);

        return [
            'person' => $normalPay->percentage($percentages['person'] * 100),
            'gym' => $normalPay->percentage($percentages['gym'] * 100),
        ];
    }

    /**
     * @return array{person: int, gym: int}
     */
    public static function percentages(CarbonImmutable $month): array
    {
        return DatedTable::inMonth(self::PERCENTAGES, $month);
    }
}
