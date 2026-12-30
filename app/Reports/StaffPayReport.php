<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SheetLine;
use Carbon\CarbonImmutable;

/**
 * What everyone's pay for a month comes to (ADR 0080), a column for each kind
 * of amount, so an accountant can add them up and file the tax and pension.
 * Only the people whose pay the reader sees; amounts taken off are below
 * zero.
 */
final class StaffPayReport extends Report
{
    public function __construct(
        private readonly Organization $gym,
        private readonly CarbonImmutable $month,
        private readonly Staff $reader,
    ) {}

    public function name(): string
    {
        return 'staff-pay';
    }

    public function headings(): array
    {
        return [
            'Staff member', 'Role', 'Paid', 'Rate',
            'Salary', 'Hourly pay', 'Training sessions', 'Extra hours', 'Changes to the month before', 'Allowances', 'Additions',
            'Missed shifts', 'Late or gone early', 'Unpaid leave', 'Repeating deductions', 'Deductions', 'Advance taken back', 'Income tax', 'Pension',
            'To pay', 'Gym\'s pension', 'Currency', 'Status', 'Paid on', 'Method', 'Reference',
        ];
    }

    public function rows(): iterable
    {
        $people = MonthPay::people($this->gym, $this->month, $this->reader);
        $sheets = app(PaySheets::class)->of($this->gym, $this->month, $people, CarbonImmutable::now());
        $pays = MonthPay::query()->where('month', $this->month->toDateString())->get()->keyBy('staff_id');

        foreach ($people as $person) {
            $sheet = $sheets[$person->id] ?? null;

            if ($sheet === null) {
                continue;
            }

            $pay = $pays->get($person->id);

            yield [
                (string) $person->user?->name,
                $person->role->value,
                $sheet->basis->value,
                (string) $sheet->rate?->toDecimal(),
                ...array_map(fn (PayLineKind $kind): string => self::sumOf($sheet, $kind), PayLineKind::cases()),
                $sheet->net()->toDecimal(),
                $sheet->owedToTheAuthorities()['gym_pension']->toDecimal(),
                $sheet->net()->currency->value,
                $sheet->status->value,
                $this->day($pay?->paid_on),
                (string) $pay?->paid_method?->value,
                (string) $pay?->paid_reference,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->gym;
    }

    protected function describeDays(): string
    {
        return $this->month->format('Y-m');
    }

    private static function sumOf(PaySheet $sheet, PayLineKind $kind): string
    {
        return $sheet->totalOf(fn (SheetLine $line): bool => $line->kind === $kind)->toDecimal();
    }
}
