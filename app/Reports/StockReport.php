<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;

/**
 * Each product's stock at each of the branches over the period (ADR 0073),
 * one row a product and branch that had stock by its end: how many there
 * were when it began, what came in, was sold, came back from voided sales
 * and was found different when counted, and how many were left at its
 * end, with their worth at the cost price.
 */
final class StockReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'stock';
    }

    public function headings(): array
    {
        return ['Product', 'Branch', 'At the start', 'Received', 'Sold', 'Back from voided sales', 'Counted difference', 'At the end', 'Low at', 'Running low', 'Cost each', 'Worth at cost', 'Currency', 'Archived'];
    }

    public function rows(): iterable
    {
        $products = Product::query()->withTrashed()->get()->keyBy('id');
        $branches = Branch::query()->get()->keyBy('id');

        foreach ($this->figures() as $row) {
            $product = $products->get((int) $row->product_id);
            $branch = $branches->get((int) $row->branch_id);

            if (! $product instanceof Product || ! $branch instanceof Branch) {
                continue;
            }

            $atTheEnd = (int) $row->at_the_end;

            yield [
                $product->name,
                $branch->name,
                (string) (int) $row->at_the_start,
                (string) (int) $row->received,
                (string) -(int) $row->sold,
                (string) (int) $row->voided,
                (string) (int) $row->counted,
                (string) $atTheEnd,
                (string) $product->low_stock_at,
                $product->isLowAt($atTheEnd) ? 'Yes' : 'No',
                $product->cost()?->toDecimal() ?? '',
                $product->cost_minor === null ? '' : Money::ofMinor($product->cost_minor * max(0, $atTheEnd), $product->price->currency)->toDecimal(),
                $product->price->currency->value,
                $product->trashed() ? 'Yes' : 'No',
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
     * @return iterable<object{product_id: int, branch_id: int, at_the_start: int, received: int, sold: int, voided: int, counted: int, at_the_end: int}>
     */
    private function figures(): iterable
    {
        $start = $this->period->startsAt();
        $within = 'moved_at >= ? AND kind = ?';

        return StockMovement::query()
            ->atBranches($this->period->branchIds)
            ->where('moved_at', '<', $this->period->endsBefore())
            ->groupBy('product_id', 'branch_id')
            ->orderBy('product_id')
            ->orderBy('branch_id')
            ->selectRaw('product_id, branch_id')
            ->selectRaw('COALESCE(SUM(change) FILTER (WHERE moved_at < ?), 0) AS at_the_start', [$start])
            ->selectRaw("COALESCE(SUM(change) FILTER (WHERE {$within}), 0) AS received", [$start, StockMovement::DELIVERY])
            ->selectRaw("COALESCE(SUM(change) FILTER (WHERE {$within}), 0) AS sold", [$start, StockMovement::SALE])
            ->selectRaw("COALESCE(SUM(change) FILTER (WHERE {$within}), 0) AS voided", [$start, StockMovement::SALE_VOIDED])
            ->selectRaw("COALESCE(SUM(change) FILTER (WHERE {$within}), 0) AS counted", [$start, StockMovement::COUNT])
            ->selectRaw('SUM(change) AS at_the_end')
            ->toBase()
            ->get();
    }
}
