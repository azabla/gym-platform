<?php

namespace App\Http\Resources\V1;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\SheetLine;
use App\Domains\Payroll\Sheets\Suggestion;
use App\Domains\Shared\Money\Money;

/**
 * One person's pay for a month (ADR 0080), as the staff app shows it: what it
 * comes to and what to look at first, and in full its lines, what is still
 * suggested, and who approved and paid it. Moments are in the gym's time zone.
 */
final class PayDetails
{
    /** What to load with a month of pay before giving it in full. */
    public const RELATIONS = ['sentBy.user', 'approvedBy.user', 'paidBy.user'];

    /**
     * @param  Money|null  $paidElsewhere  what salary expenses of the month name them for
     * @return array{staff: array{id: int, name: string, role: string, archived: bool}, status: string, basis: string, rate: Money|null, earned: Money, taken_off: Money, net: Money, to_decide: int, clock_outs_to_check: int, needs_agreement_in_writing: bool, salary_expenses: Money|null}
     */
    public static function inShort(Staff $person, PaySheet $sheet, ?Money $paidElsewhere): array
    {
        return [
            'staff' => ['id' => $person->id, 'name' => (string) $person->user?->name, 'role' => $person->role->value, 'archived' => $person->trashed()],
            'status' => $sheet->status->value,
            'basis' => $sheet->basis->value,
            'rate' => $sheet->rate,
            'earned' => $sheet->earned(),
            'taken_off' => $sheet->takenOff(),
            'net' => $sheet->net(),
            'to_decide' => count($sheet->undecided()),
            'clock_outs_to_check' => $sheet->facts->hours->toCheck,
            'needs_agreement_in_writing' => $sheet->takesOffMoreThanAThird(),
            'salary_expenses' => $paidElsewhere,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function inFull(Staff $person, PaySheet $sheet, ?Money $paidElsewhere, ?MonthPay $pay, string $timezone): array
    {
        $by = fn (?Staff $staff): ?array => $staff === null ? null : ['id' => $staff->id, 'name' => (string) $staff->user?->name];

        return [
            ...self::inShort($person, $sheet, $paidElsewhere),
            'lines' => self::lines($sheet),
            'suggestions' => array_map(fn (Suggestion $suggestion): array => [
                'kind' => $suggestion->kind->value,
                'amount' => $suggestion->amount,
                'decided' => $suggestion->decided,
                'changed_since_decided' => $suggestion->changedSinceDecided,
                'details' => (object) $suggestion->details,
            ], $sheet->suggestions),
            'agreed_in_writing' => $pay !== null && $pay->agreed_in_writing,
            'sent_at' => $pay?->sent_at?->setTimezone($timezone)->toIso8601String(),
            'sent_by' => $by($pay?->sentBy),
            'approved_at' => $pay?->approved_at?->setTimezone($timezone)->toIso8601String(),
            'approved_by' => $by($pay?->approvedBy),
            'paid_on' => $pay?->paid_on?->toDateString(),
            'method' => $pay?->paid_method?->value,
            'reference' => $pay?->paid_reference,
            'paid_by' => $by($pay?->paidBy),
        ];
    }

    /**
     * A month they were paid for, as on their payslip.
     *
     * @return array{id: int, month: string, basis: string, rate: Money|null, earned: Money, taken_off: Money, net: Money, paid_on: string|null, method: string|null, reference: string|null, lines: list<array{kind: string, amount: Money, note: string|null, details: object}>}
     */
    public static function payslip(MonthPay $pay): array
    {
        $sheet = $pay->sheet();

        return [
            'id' => $pay->id,
            'month' => $pay->month->format('Y-m'),
            'basis' => $sheet->basis->value,
            'rate' => $sheet->rate,
            'earned' => $sheet->earned(),
            'taken_off' => $sheet->takenOff(),
            'net' => $sheet->net(),
            'paid_on' => $pay->paid_on?->toDateString(),
            // With nothing left to pay out, it wasn't paid by any method.
            'method' => $pay->expense_id === null ? null : $pay->paid_method?->value,
            'reference' => $pay->paid_reference,
            'lines' => self::lines($sheet),
        ];
    }

    /**
     * What counts, in a payslip's order: below zero when it is taken off. The
     * details are the figures it comes from, such as minutes.
     *
     * @return list<array{kind: string, amount: Money, note: string|null, details: object}>
     */
    private static function lines(PaySheet $sheet): array
    {
        return array_map(fn (SheetLine $line): array => [
            'kind' => $line->kind->value,
            'amount' => $line->amount,
            'note' => $line->note,
            'details' => (object) $line->details,
        ], $sheet->lines);
    }
}
