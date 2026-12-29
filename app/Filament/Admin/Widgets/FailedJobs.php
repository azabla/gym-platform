<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\SystemHealth;
use App\Domains\Notifications\Sms\SmsCounts;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Kinds of background job that failed, by job and error (ADR 0083).
 */
class FailedJobs extends TableWidget
{
    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Failed jobs')
            ->description('By job and error, the latest first. What a job was about isn\'t shown, as it can name a member; the server\'s log has the rest.')
            ->records(fn (): array => app(SystemHealth::class)->failedJobs())
            ->columns([
                TextColumn::make('job'),
                TextColumn::make('error')->color('danger'),
                TextColumn::make('times')->numeric()->alignEnd(),
                TextColumn::make('last_at')->label('Last failed')->dateTime('j M Y, H:i', SmsCounts::TIMEZONE),
            ])
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->emptyStateHeading('No failed jobs')
            ->emptyStateDescription('Messages and imports that fail for good show here.')
            ->paginated(false);
    }
}
