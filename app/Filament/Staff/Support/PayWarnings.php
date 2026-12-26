<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Shared\Money\Money;

/**
 * What to look at before someone's pay is approved (ADR 0080). None of it
 * stops an owner but taking off more than a third, which needs the person's
 * written word.
 */
final class PayWarnings
{
    /**
     * In a few words, for the list of everyone's pay.
     *
     * @param  Money|null  $paidElsewhere  what salary expenses of the month name them for
     * @return list<string>
     */
    public static function inShort(PaySheet $sheet, ?Money $paidElsewhere): array
    {
        return array_values(array_filter([
            self::toDecide($sheet) === 0 ? null : trans_choice('{1} 1 to decide|[2,*] :count to decide', self::toDecide($sheet)),
            $sheet->facts->hours->toCheck === 0 ? null : trans_choice('{1} 1 clock-out to check|[2,*] :count clock-outs to check', $sheet->facts->hours->toCheck),
            $sheet->takesOffMoreThanAThird() ? __('Over a third off') : null,
            $paidElsewhere === null ? null : __('Salary expense: :amount', ['amount' => $paidElsewhere->format()]),
        ]));
    }

    /**
     * In full, for the page of the person's month and its approval.
     *
     * @return list<string>
     */
    public static function inFull(PaySheet $sheet, ?Money $paidElsewhere): array
    {
        return array_values(array_filter([
            self::toDecide($sheet) === 0 ? null : trans_choice('{1} 1 suggestion isn\'t decided yet, so it doesn\'t count.|[2,*] :count suggestions aren\'t decided yet, so they don\'t count.', self::toDecide($sheet)),
            $sheet->facts->hours->toCheck === 0 ? null : trans_choice('{1} 1 clock-out still needs checking on Clock-ins, so the hours may change.|[2,*] :count clock-outs still need checking on Clock-ins, so the hours may change.', $sheet->facts->hours->toCheck),
            $sheet->takesOffMoreThanAThird() ? __('The gym takes more than a third of the pay off. That needs the person\'s agreement in writing.') : null,
            $paidElsewhere === null ? null : __('Salary expenses this month already name them, for :amount. Check they aren\'t paid twice.', ['amount' => $paidElsewhere->format()]),
        ]));
    }

    private static function toDecide(PaySheet $sheet): int
    {
        return count($sheet->undecided());
    }
}
