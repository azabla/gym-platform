<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Shared\Dates\ReadableDate;
use Illuminate\Support\Str;

/**
 * A bank file to upload or copy from (ADR 0086), one transfer a row. No bank
 * gave us its own format, so it has what each of them asks for. In English,
 * as the banks' forms are.
 */
final class BankFileReport extends Report
{
    public function __construct(private readonly Organization $gym, private readonly BankFile $file) {}

    public function name(): string
    {
        return 'salaries-'.Str::slug($this->bank());
    }

    public function headings(): array
    {
        return ['No', 'Name', 'Bank', 'Account number', 'Amount', 'Currency', 'Reason'];
    }

    public function rows(): iterable
    {
        $reason = 'Salary '.ReadableDate::month($this->file->month, 'en');

        foreach ($this->file->lines()->get() as $index => $line) {
            yield [
                (string) ($index + 1),
                $line->holder_name,
                $this->bank(),
                (string) $line->number,
                $line->amount->toDecimal(),
                $line->amount->currency->value,
                $reason,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->gym;
    }

    protected function describeDays(): string
    {
        // The number tells two files of a month apart, such as after a transfer failed.
        return "{$this->file->month->format('Y-m')}-{$this->file->id}";
    }

    private function bank(): string
    {
        return $this->file->bank === Bank::Other ? (string) $this->file->other_bank : $this->file->bank->label();
    }
}
