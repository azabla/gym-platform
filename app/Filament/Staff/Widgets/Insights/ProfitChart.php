<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Insights;

use App\Filament\Staff\Support\TranslatesItsHeading;
use App\Insights\Insight;
use Filament\Widgets\ChartWidget;

/**
 * Money taken and spent each month, with the profit between them (ADR 0047).
 */
class ProfitChart extends ChartWidget
{
    use ReadsInsightFilters;
    use TranslatesItsHeading;

    protected static ?int $sort = 9;

    protected ?string $heading = 'Profit by month';

    protected ?string $description = 'Money taken less money spent.';

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::Profit;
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
        $months = $this->insights()->profit($this->gym(), $this->months(), $this->branchIds(), $this->andTheWholeGym());

        return [
            'datasets' => [
                ['label' => __('Taken'), 'data' => array_map(fn (array $month): float => (float) $month['taken']->toDecimal(), $months), 'backgroundColor' => '#10b981'],
                ['label' => __('Spent'), 'data' => array_map(fn (array $month): float => (float) $month['spent']->toDecimal(), $months), 'backgroundColor' => '#f43f5e'],
                ['label' => __('Profit'), 'data' => array_map(fn (array $month): float => (float) $month['profit']->toDecimal(), $months), 'type' => 'line', 'borderColor' => '#0ea5e9', 'backgroundColor' => '#0ea5e9'],
            ],
            'labels' => array_map(fn (array $month): string => self::monthLabel($month['month']), $months),
        ];
    }
}
