<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every product sold at the desk shop in the period at the branches, one
 * row a line, oldest sale first (ADR 0073): the price then, and where the
 * product had a cost price then, the cost and the margin. Voided sales are
 * listed with when and why, and count for nothing.
 */
final class ShopSalesReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'shop-sales';
    }

    public function headings(): array
    {
        return ['Sale', 'Sold on', 'Branch', 'Member', 'Product', 'Quantity', 'Price each', 'Amount', 'Cost each', 'Cost', 'Margin', 'Currency', 'How paid', 'Sold by', 'Voided at', 'Void reason'];
    }

    public function rows(): iterable
    {
        foreach ($this->sales()->lazy(self::CHUNK) as $sale) {
            foreach ($sale->lines as $line) {
                $cost = $line->cost();

                yield [
                    $sale->label(),
                    $this->day($sale->sold_on),
                    $sale->branch->name,
                    $sale->member === null ? 'Walk-in' : $sale->member->full_name,
                    $line->description,
                    (string) $line->quantity,
                    $line->unit_price->toDecimal(),
                    $line->amount->toDecimal(),
                    $line->unit_cost_minor === null ? '' : Money::ofMinor($line->unit_cost_minor, $line->unit_price->currency)->toDecimal(),
                    $cost === null ? '' : $cost->toDecimal(),
                    $cost === null ? '' : $line->amount->subtract($cost)->toDecimal(),
                    $line->amount->currency->value,
                    $this->howPaid($sale),
                    (string) $sale->soldBy?->user?->name,
                    $this->moment($sale->voided_at),
                    (string) $sale->void_reason,
                ];
            }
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
     * "Cash", or "Invoice INV-7".
     */
    private function howPaid(ShopSale $sale): string
    {
        if ($sale->invoice !== null) {
            return "Invoice {$sale->invoice->label()}";
        }

        $payment = $sale->payments->sortBy('id')->first();

        return $payment instanceof Payment ? $payment->method->label() : '';
    }

    /**
     * @return Builder<ShopSale>
     */
    private function sales(): Builder
    {
        return ShopSale::query()
            ->where('sold_on', '>=', $this->period->from->toDateString())
            ->where('sold_on', '<=', $this->period->to->toDateString())
            ->atBranches($this->period->branchIds)
            ->with(['lines' => fn ($query) => $query->orderBy('id'), 'branch', 'member', 'soldBy.user', 'invoice', 'payments'])
            ->orderBy('sold_on')
            ->orderBy('id');
    }
}
