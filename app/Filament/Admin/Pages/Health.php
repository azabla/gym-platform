<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Widgets\FailedJobs;
use App\Filament\Admin\Widgets\HealthOverview;
use App\Filament\Admin\Widgets\ScheduledJobs;
use App\Filament\Admin\Widgets\SmsByDayChart;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

/**
 * How the system itself is doing, for every platform admin (ADR 0083): jobs,
 * SMS and the scheduled commands. Full admins can try failed jobs again or
 * remove them (ADR 0084).
 */
class Health extends BaseDashboard
{
    protected static string $routePath = '/health';

    protected static ?string $title = 'Health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?int $navigationSort = 9;

    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [
            HealthOverview::class,
            ScheduledJobs::class,
            FailedJobs::class,
            SmsByDayChart::class,
        ];
    }
}
