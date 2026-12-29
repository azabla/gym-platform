<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Widgets\ExpectedIncome;
use App\Filament\Admin\Widgets\GymsByMonthChart;
use App\Filament\Admin\Widgets\HealthOverview;
use App\Filament\Admin\Widgets\IncomeChart;
use App\Filament\Admin\Widgets\PlatformBillingOverview;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * The platform at a glance (ADR 0083): income and gyms joining and leaving
 * for full admins, and the system's health for every admin.
 */
class Dashboard extends BaseDashboard
{
    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [
            PlatformBillingOverview::class,
            IncomeChart::class,
            ExpectedIncome::class,
            GymsByMonthChart::class,
            HealthOverview::class,
        ];
    }
}
