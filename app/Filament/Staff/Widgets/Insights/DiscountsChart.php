<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Insights;

use App\Filament\Staff\Support\TranslatesItsHeading;
use App\Insights\Insight;
use Filament\Widgets\ChartWidget;

/**
 * What came off list prices each month, stacked by where it came from (ADR 0060).
 */
class DiscountsChart extends ChartWidget
{
    use ReadsInsightFilters;
    use TranslatesItsHeading;

    protected static ?int $sort = 11;

    protected ?string $heading = 'Discounts by month';

    protected ?string $description = 'What came off list prices, by promo code, discount group or typed at the desk.';

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::Discounts;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $months = $this->insights()->discounts($this->gym(), $this->months(), $this->branchIds())['months'];
        $source = fn (string $source): array => array_map(fn (array $month): float => (float) $month['by_source'][$source]->toDecimal(), $months);

        return [
            'datasets' => [
                ['label' => __('Promo codes'), 'data' => $source('promo_code'), 'backgroundColor' => '#0ea5e9', 'stack' => 'discounts'],
                ['label' => __('Discount groups'), 'data' => $source('discount_group'), 'backgroundColor' => '#8b5cf6', 'stack' => 'discounts'],
                ['label' => __('Typed at the desk'), 'data' => $source('typed'), 'backgroundColor' => '#f59e0b', 'stack' => 'discounts'],
            ],
            'labels' => array_map(fn (array $month): string => self::monthLabel($month['month']), $months),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true]]];
    }
}
