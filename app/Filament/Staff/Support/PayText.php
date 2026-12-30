<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shared\Money\Money;

/**
 * Staff pay in words (ADR 0080), the same on every page and on the payslip:
 * what someone is paid, and the figures each line comes from.
 */
final class PayText
{
    /**
     * "8,000.00 ETB a month".
     */
    public static function terms(PayBasis $basis, ?Money $amount): string
    {
        return match ($basis) {
            PayBasis::Monthly => __(':amount a month', ['amount' => (string) $amount?->format()]),
            PayBasis::Hourly => __(':amount an hour', ['amount' => (string) $amount?->format()]),
            PayBasis::Sessions, PayBasis::None => __($basis->label()),
        };
    }

    /**
     * What a line comes from, such as "2 shifts, 16 h", or null when there is
     * nothing to add to its name.
     *
     * @param  array<string, int|string>  $details
     */
    public static function from(PayLineKind $kind, array $details): ?string
    {
        $number = fn (string $key): int => (int) ($details[$key] ?? 0);
        $time = fn (string $key): string => ShiftTexts::duration($number($key));
        $money = fn (string $key): string => Money::ofMinor($number($key))->format();

        return match ($kind) {
            PayLineKind::Salary => $number('days') === $number('of_days') ? null : __(':days of the month\'s :of_days days', ['days' => $number('days'), 'of_days' => $number('of_days')]),
            PayLineKind::Hours => __(':time at :amount an hour', ['time' => $time('minutes'), 'amount' => $money('rate_minor')]),
            PayLineKind::Sessions => trans_choice('{0} None marked yet|{1} 1 session|[2,*] :count sessions', $number('sessions')),
            PayLineKind::ExtraHours => __(':time past their shifts, at :percent% of an hour\'s pay', ['time' => $time('minutes'), 'percent' => $number('percent')]),
            PayLineKind::Missed => trans_choice('{1} 1 shift, :time|[2,*] :count shifts, :time', $number('shifts'), ['time' => $time('minutes')]),
            PayLineKind::Late => trans_choice('{1} Once, :time|[2,*] :count times, :time in all', $number('times'), ['time' => $time('minutes')]),
            PayLineKind::Unpaid => trans_choice('{1} 1 day, :time|[2,*] :count days, :time', $number('days'), ['time' => $time('minutes')]),
            PayLineKind::Carried => self::changes($details),
            PayLineKind::Advance => __(':left was left to take back', ['left' => $money('left_minor')]),
            PayLineKind::IncomeTax => __('On :amount', ['amount' => $money('on_minor')]),
            PayLineKind::Pension => __(':percent% of :amount', ['percent' => $number('percent'), 'amount' => $money('on_minor')]),
            PayLineKind::Allowance => implode(' · ', array_filter([
                $number('days') === $number('of_days') ? null : __(':days of the month\'s :of_days days', ['days' => $number('days'), 'of_days' => $number('of_days')]),
                $number('untaxed_minor') === 0 ? null : __(':amount untaxed', ['amount' => $money('untaxed_minor')]),
            ])) ?: null,
            PayLineKind::Addition, PayLineKind::RepeatingDeduction, PayLineKind::Deduction => null,
        };
    }

    /**
     * The first days pay may change on, as "2026-12-01" => "Dec 2026".
     *
     * @return array<string, string>
     */
    public static function monthsToStart(): array
    {
        $gym = app(CurrentOrganization::class)->get();
        $options = [];

        for ($month = PayTerms::earliestStart($gym); $month->lessThanOrEqualTo(PayTerms::latestStart($gym)); $month = $month->addMonth()) {
            $options[$month->toDateString()] = Dates::month($month);
        }

        return $options;
    }

    /**
     * What changed in the month before since its pay was approved: "Nov 2026:
     * sessions +2, missed shifts −8 h".
     *
     * @param  array<string, int|string>  $details
     */
    private static function changes(array $details): string
    {
        $time = fn (string $key): string => self::signed((int) $details[$key], ShiftTexts::duration(abs((int) $details[$key])));
        $changes = array_filter([
            ($details['sessions'] ?? 0) === 0 ? null : __('sessions :change', ['change' => self::signed((int) $details['sessions'], (string) abs((int) $details['sessions']))]),
            ($details['worked_minutes'] ?? 0) === 0 ? null : __('hours worked :change', ['change' => $time('worked_minutes')]),
            ($details['extra_minutes'] ?? 0) === 0 ? null : __('extra hours :change', ['change' => $time('extra_minutes')]),
            ($details['missed_minutes'] ?? 0) === 0 ? null : __('missed shifts :change', ['change' => $time('missed_minutes')]),
            ($details['late_minutes'] ?? 0) === 0 ? null : __('late or gone early :change', ['change' => $time('late_minutes')]),
            ($details['unpaid_minutes'] ?? 0) === 0 ? null : __('unpaid leave :change', ['change' => $time('unpaid_minutes')]),
        ]);
        $month = Dates::month((string) ($details['month'] ?? 'now'));

        return $changes === [] ? $month : "{$month}: ".implode(', ', $changes);
    }

    private static function signed(int $change, string $size): string
    {
        return ($change < 0 ? '−' : '+').$size;
    }
}
