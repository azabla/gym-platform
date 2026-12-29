<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\SystemHealth;
use App\Domains\Notifications\Sms\SmsCounts;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Every scheduled command with its last run, and whether it is late (ADR 0083).
 */
class ScheduledJobs extends TableWidget
{
    protected static ?int $sort = 7;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Scheduled jobs')
            ->description('What the system does by itself. One is late when it hasn\'t run well '.SystemHealth::GRACE_MINUTES.' minutes after its time.')
            ->records(fn (): array => app(SystemHealth::class)->commands())
            ->columns([
                TextColumn::make('command')->label('Job')->description(fn (array $record): string => $record['about'])->wrap(),
                TextColumn::make('state')->badge()->color(fn (string $state): string => match ($state) {
                    SystemHealth::ON_TIME => 'success',
                    SystemHealth::LATE, SystemHealth::FAILED => 'danger',
                    SystemHealth::NOT_YET => 'warning',
                    default => 'gray',
                }),
                TextColumn::make('succeeded_at')->label('Last ran well')->dateTime('j M Y, H:i', SmsCounts::TIMEZONE)->placeholder('Never'),
                TextColumn::make('seconds')->label('Took')->suffix(' s')->alignEnd()->placeholder('—'),
                TextColumn::make('failed_at')->label('Last failed')->dateTime('j M Y, H:i', SmsCounts::TIMEZONE)->placeholder('Never'),
                TextColumn::make('next_at')->label('Next')->dateTime('j M Y, H:i', SmsCounts::TIMEZONE)->placeholder('—'),
            ])
            ->paginated(false);
    }
}
