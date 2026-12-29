<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\GymsByMonth;
use App\Filament\Admin\Support\ForFullAdmins;
use Filament\Widgets\ChartWidget;

/**
 * Gyms opened, beginning to pay after their trial, paused and closed in each
 * of the last 12 months (ADR 0083).
 */
class GymsByMonthChart extends ChartWidget
{
    use ForFullAdmins;

    private const LINES = [
        'opened' => ['Opened', '#6366f1'],
        'began_paying' => ['Began paying after a trial', '#10b981'],
        'paused' => ['Paused', '#f59e0b'],
        'closed' => ['Closed', '#f43f5e'],
    ];

    protected static ?int $sort = 4;

    protected ?string $heading = 'Gyms joining and leaving';

    protected ?string $description = 'A gym begins paying with its first payment on an invoice.';

    protected ?string $maxHeight = '260px';

    protected int|string|array $columnSpan = 'full';

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $months = app(GymsByMonth::class)->of();

        return [
            'datasets' => array_map(fn (string $figure, array $line): array => [
                'label' => $line[0],
                'data' => array_column($months, $figure),
                'backgroundColor' => $line[1],
                'borderColor' => $line[1],
            ], array_keys(self::LINES), self::LINES),
            'labels' => array_map(fn (array $month): string => $month['month']->format('M Y'), $months),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return ['scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }
}
