<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\PlatformIncome;
use App\Filament\Admin\Support\ForFullAdmins;
use Filament\Widgets\ChartWidget;

/**
 * What gyms paid the platform in each of the last 12 months (ADR 0083).
 */
class IncomeChart extends ChartWidget
{
    use ForFullAdmins;

    protected static ?int $sort = 2;

    protected ?string $heading = 'Collected by month';

    protected ?string $description = 'Payments recorded on gyms\' invoices, in ETB, by the day they were paid.';

    protected ?string $maxHeight = '260px';

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $months = app(PlatformIncome::class)->collectedByMonth();

        return [
            'datasets' => [[
                'label' => 'Collected',
                'data' => array_map(fn (array $month): float => (float) $month['collected']->toDecimal(), $months),
                'backgroundColor' => '#6366f1',
                'borderColor' => '#6366f1',
            ]],
            'labels' => array_map(fn (array $month): string => $month['month']->format('M Y'), $months),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return ['plugins' => ['legend' => ['display' => false]], 'scales' => ['y' => ['beginAtZero' => true]]];
    }
}
