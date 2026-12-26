<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Statutory;

use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Ethiopia's income tax on a month's employment pay (ADR 0080). Each part of
 * the pay is taxed at its band's rate. The bands are kept by the month they
 * start, so when the law changes a new table is added and past months keep
 * theirs.
 */
final class IncomeTax
{
    /**
     * Each table, by its first month: up to how many birr a band goes, and
     * its rate in percent. The last band has no end.
     */
    private const BANDS = [
        // Income Tax (Amendment) Proclamation No. 1395/2025.
        '2025-07' => [[2_000, 0], [4_000, 15], [7_000, 20], [10_000, 25], [14_000, 30], [null, 35]],
    ];

    /**
     * The tax on a month's pay, before the person's pension is taken from it.
     */
    public static function on(Money $pay, CarbonImmutable $month): Money
    {
        $tax = Money::zero($pay->currency);
        $from = 0;

        foreach (DatedTable::inMonth(self::BANDS, $month) as [$upTo, $percent]) {
            $until = $upTo === null ? $pay->minor : min($pay->minor, $upTo * $pay->currency->minorPerMajor());

            if ($until <= $from) {
                break;
            }

            $tax = $tax->add(Money::ofMinor($until - $from, $pay->currency)->percentage($percent * 100));
            $from = $until;
        }

        return $tax;
    }
}
