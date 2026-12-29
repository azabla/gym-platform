<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Domains\Notifications\Sms\SmsCounts;
use Filament\Widgets\ChartWidget;

/**
 * SMS sent and failed on each of the last 30 days (ADR 0083).
 */
class SmsByDayChart extends ChartWidget
{
    protected static ?int $sort = 6;

    protected ?string $heading = 'SMS by day';

    protected ?string $description = 'All gyms together. One that is tried again counts as failed each time it fails.';

    protected ?string $maxHeight = '240px';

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
        $days = SmsCounts::ofLast(30);

        return [
            'datasets' => [
                ['label' => 'Sent', 'data' => array_column($days, 'sent'), 'backgroundColor' => '#6366f1', 'borderColor' => '#6366f1'],
                ['label' => 'Failed', 'data' => array_column($days, 'failed'), 'backgroundColor' => '#f43f5e', 'borderColor' => '#f43f5e'],
            ],
            'labels' => array_map(fn (array $day): string => $day['day']->format('j M'), $days),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOptions(): array
    {
        return ['scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true, 'beginAtZero' => true, 'ticks' => ['precision' => 0]]]];
    }
}
