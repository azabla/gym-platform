<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Models\Expense;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every expense paid in the period at the branches, and the whole gym's too
 * when asked, oldest first, as the expenses list shows them (ADR 0047).
 * Voided ones are listed with when and why, and don't count.
 */
final class ExpensesReport extends Report
{
    public function __construct(
        private readonly ReportPeriod $period,
        private readonly bool $andTheWholeGym,
    ) {}

    public function name(): string
    {
        return 'expenses';
    }

    public function headings(): array
    {
        return ['Paid on', 'Category', 'Amount', 'Currency', 'Branch', 'Method', 'Paid to', 'Reference', 'Note', 'Recorded by', 'Repeating', 'Receipt', 'Voided at', 'Void reason'];
    }

    public function rows(): iterable
    {
        foreach ($this->expenses()->lazy(self::CHUNK) as $expense) {
            yield [
                $this->day($expense->paid_on),
                $expense->category->displayName(),
                $expense->amount->toDecimal(),
                $expense->amount->currency->value,
                $expense->branch === null ? 'Whole gym' : (string) $expense->branch->name,
                $expense->method->label(),
                (string) $expense->payee,
                (string) $expense->reference,
                (string) ($expense->staffPayText() ?? $expense->note),
                (string) $expense->recordedBy?->user?->name,
                $expense->repeating_expense_id === null ? 'No' : 'Yes',
                $expense->receipt_path === null ? 'No' : 'Yes',
                $this->moment($expense->voided_at),
                (string) $expense->void_reason,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->period->gym;
    }

    protected function describeDays(): string
    {
        return $this->period->describe();
    }

    /**
     * @return Builder<Expense>
     */
    private function expenses(): Builder
    {
        return Expense::query()
            ->where('paid_on', '>=', $this->period->from->toDateString())
            ->where('paid_on', '<=', $this->period->to->toDateString())
            ->atBranches($this->period->branchIds, $this->andTheWholeGym)
            ->with(['category', 'branch', 'recordedBy.user'])
            ->orderBy('paid_on')
            ->orderBy('id');
    }
}
