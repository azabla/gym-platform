<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\SystemHealth;
use App\Domains\Notifications\Sms\SmsCounts;
use App\Filament\Admin\Pages\Health;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * The system's health at a glance, for every platform admin (ADR 0083).
 */
class HealthOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 5;

    protected ?string $heading = 'Health of the system';

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $health = app(SystemHealth::class);
        $jobs = $health->jobs();
        $sms = SmsCounts::ofLast(1)[0];
        $states = array_count_values(array_column($health->commands(), 'state'));
        $wrong = ($states[SystemHealth::FAILED] ?? 0) + ($states[SystemHealth::LATE] ?? 0);
        $notYet = $states[SystemHealth::NOT_YET] ?? 0;
        $hasRun = $wrong > 0 || isset($states[SystemHealth::ON_TIME]);
        $waitingSince = $jobs['oldest_waiting_since'];
        $isStuck = $waitingSince !== null && $waitingSince->lessThan(now()->subMinutes(SystemHealth::LONGEST_WAIT_MINUTES));

        return [
            Stat::make('Failed jobs, last 24 hours', number_format($jobs['failed_last_24_hours']))
                ->description(number_format($jobs['failed']).' kept in all')
                ->descriptionIcon(Heroicon::OutlinedExclamationTriangle)
                ->color($jobs['failed_last_24_hours'] > 0 ? 'danger' : 'success')
                ->url(Health::getUrl()),
            Stat::make('Jobs waiting', number_format($jobs['waiting']))
                ->description($waitingSince === null ? 'Nothing waits' : 'The oldest since '.$waitingSince->diffForHumans())
                ->descriptionIcon(Heroicon::OutlinedQueueList)
                ->color($isStuck ? 'danger' : 'success')
                ->url(Health::getUrl()),
            Stat::make('SMS sent today', number_format($sms['sent']))
                ->description(number_format($sms['failed']).' failed')
                ->descriptionIcon(Heroicon::OutlinedChatBubbleLeftRight)
                ->color($sms['failed'] > 0 ? 'warning' : 'success')
                ->url(Health::getUrl()),
            Stat::make('Scheduled jobs late or failed', number_format($wrong))
                ->description(match (true) {
                    $wrong > 0 => 'See which on Health',
                    ! $hasRun => 'None has run yet',
                    $notYet > 0 => number_format($notYet).' not run yet',
                    default => 'All on time',
                })
                ->descriptionIcon(Heroicon::OutlinedClock)
                ->color(match (true) {
                    $wrong > 0 => 'danger',
                    ! $hasRun => 'warning',
                    default => 'success',
                })
                ->url(Health::getUrl()),
        ];
    }
}
