<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\Organization;

/**
 * Every invoice with something still owed after its due date, as of the
 * gym's today, the longest overdue first (ADR 0072): who owes it, their
 * phone, how late it is and what is still owed, to call them.
 */
final class OverdueInvoicesReport extends Report
{
    /**
     * @param  list<int>|null  $branchIds
     */
    public function __construct(
        private readonly Organization $gym,
        private readonly ?array $branchIds = null,
    ) {}

    public function name(): string
    {
        return 'overdue-invoices';
    }

    public function headings(): array
    {
        return ['Invoice', 'Member', 'Phone', 'Branch', 'Raised on', 'Due on', 'Days overdue', 'Total', 'Still owed', 'Currency', 'Repeating'];
    }

    public function rows(): iterable
    {
        $today = $this->gym->today();

        foreach (Invoice::query()->overdueOn($today)->atBranches($this->branchIds)->with(['member', 'branch'])->orderBy('due_on')->orderBy('id')->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            /** @var array<int, Invoice> $invoices */
            $invoices = $chunk->keyBy('id')->all();
            $balances = Payment::balancesOfInvoices($invoices);

            foreach ($invoices as $invoice) {
                yield [
                    $invoice->label(),
                    $invoice->member->full_name,
                    (string) $invoice->member->phone,
                    $invoice->branch->name,
                    $this->day($invoice->issued_on),
                    $this->day($invoice->due_on),
                    $invoice->due_on === null ? '' : (string) (int) $invoice->due_on->diffInDays($today),
                    $invoice->total->toDecimal(),
                    $balances[$invoice->id]->balanceDue->toDecimal(),
                    $invoice->total->currency->value,
                    $invoice->repeating_invoice_id === null ? 'no' : 'yes',
                ];
            }
        }
    }

    protected function gym(): Organization
    {
        return $this->gym;
    }

    protected function describeDays(): string
    {
        return $this->gym->today()->toDateString();
    }
}
