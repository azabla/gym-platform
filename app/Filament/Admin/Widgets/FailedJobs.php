<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\JobsThatFailed;
use App\Dashboards\SystemProblems;
use App\Domains\Notifications\Sms\SmsCounts;
use App\Filament\Admin\Support\AdminAccess;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Kinds of background job that failed, by job and error (ADR 0083), for full
 * admins to try again or remove (ADR 0084).
 */
class FailedJobs extends TableWidget
{
    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Failed jobs')
            ->description('By job and error, the latest first. What a job was about isn\'t shown, as it can name a member; the server\'s log has the rest. They are deleted after 30 days.')
            ->records(fn (): array => app(JobsThatFailed::class)->kinds())
            ->columns([
                TextColumn::make('job'),
                TextColumn::make('error')->color('danger'),
                TextColumn::make('times')->numeric()->alignEnd(),
                TextColumn::make('last_at')->label('Last failed')->dateTime('j M Y, H:i', SmsCounts::TIMEZONE),
            ])
            ->recordActions([
                Action::make('tryAgain')
                    ->label('Try again')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->authorize(AdminAccess::isFull(...))
                    ->visible(fn (array $record): bool => $record['can_try'] > 0)
                    ->requiresConfirmation()
                    ->modalIcon(Heroicon::OutlinedArrowPath)
                    ->modalHeading(fn (array $record): string => 'Try '.$record['job'].' again')
                    ->modalDescription(fn (array $record): string => self::whatIsTried($record))
                    ->modalSubmitActionLabel('Try again')
                    ->action(function (array $record): void {
                        ['tried' => $tried, 'broken' => $broken] = app(JobsThatFailed::class)->tryAgain($record['__key'], AdminAccess::admin());

                        if ($broken > 0) {
                            Notification::make()->danger()->persistent()
                                ->title(ucfirst(self::jobs($broken)).' can\'t be tried again')
                                ->body('What they need can\'t be read any more. Remove them here; the server\'s log says why.')
                                ->send();
                        }

                        if ($tried > 0 || $broken === 0) {
                            self::say($tried, 'put back in the queue. Any that fail again come back here.');
                        }
                    }),
                Action::make('remove')
                    ->label('Remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->authorize(AdminAccess::isFull(...))
                    ->requiresConfirmation()
                    ->modalIcon(Heroicon::OutlinedTrash)
                    ->modalHeading(fn (array $record): string => 'Remove '.$record['job'])
                    ->modalDescription(fn (array $record): string => 'Deletes '.self::jobs($record['times']).' for good. What they were to do, such as sending a message, is never done.')
                    ->modalSubmitActionLabel('Remove')
                    ->action(function (array $record): void {
                        self::say(app(JobsThatFailed::class)->remove($record['__key'], AdminAccess::admin()), 'removed.');
                    }),
            ])
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->emptyStateHeading('No failed jobs')
            ->emptyStateDescription('Messages and imports that fail for good show here.')
            ->paginated(false);
    }

    /**
     * @param  array{times: int, can_try: int}  $record
     */
    private static function whatIsTried(array $record): string
    {
        $now = min($record['can_try'], JobsThatFailed::MOST_AT_ONCE);
        $rest = $record['can_try'] - $now;
        $old = $record['times'] - $record['can_try'];

        return implode(' ', array_filter([
            'Puts '.self::jobs($now).' back in the queue. Messages go to whoever they were for.',
            $rest > 0 ? 'The other '.number_format($rest).' can be tried after that.' : '',
            $old > 0 ? number_format($old).' failed more than '.JobsThatFailed::TRY_WITHIN_HOURS.' hours ago and '.($old === 1 ? 'is' : 'are').' left: too late to be of use.' : '',
        ]));
    }

    private static function jobs(int $count): string
    {
        return $count === 1 ? '1 job' : number_format($count).' jobs';
    }

    private static function say(int $count, string $done): void
    {
        app(SystemProblems::class)->check();

        $count === 0
            ? Notification::make()->warning()->title('Nothing to do: they are gone already.')->send()
            : Notification::make()->success()->title(ucfirst(self::jobs($count)).' '.$done)->send();
    }
}
