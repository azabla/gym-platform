<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPacks\RelationManagers;

use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Resources\TrainingSessions\TrainingSessionResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Tables;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The training's sessions, newest first, with how many are used, booked and
 * left, and the same actions as the sessions list (ADR 0052).
 */
class SessionsRelationManager extends RelationManager
{
    protected static string $relationship = 'sessions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Sessions');
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCalendarDays, __('No sessions yet'), __('Book the first with Book session.'))
            ->defaultSort('starts_at', 'desc')
            ->description(fn (): string => $this->countsOf($this->getOwnerRecord()))
            ->modifyQueryUsing(fn ($query) => $query->with(['bookedBy.user', 'markedBy.user']))
            ->columns([
                TextColumn::make('starts_at')->label(__('When'))
                    ->formatStateUsing(fn (TrainingSession $record): string => TrainingSessionResource::whenOf($record))
                    ->description(fn (TrainingSession $record): string => __(':count minutes', ['count' => $record->minutes]))
                    ->sortable(),
                Tables::badge('status'),
                TextColumn::make('note')->label(__('Note'))->limit(60)->placeholder(__('None')),
                TextColumn::make('markedBy.user.name')->label(__('Marked by'))->placeholder('—')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(TrainingSessionStatus::class)),
            ])
            ->recordActions([
                ActionGroup::make([
                    TrainingSessionResource::confirmAction(),
                    TrainingSessionResource::declineAction(),
                    TrainingSessionResource::markAction('markDone', __('Mark done'), Heroicon::OutlinedCheckCircle, 'success', TrainingSessionStatus::Done),
                    TrainingSessionResource::markAction('markNoShow', __('Mark no-show'), Heroicon::OutlinedNoSymbol, 'warning', TrainingSessionStatus::NoShow),
                    TrainingSessionResource::cancelAction(),
                ]),
            ]);
    }

    /**
     * "3 used, 2 booked, 5 left to book, of 10."
     */
    private function countsOf(Model $pack): string
    {
        if (! $pack instanceof TrainingPack) {
            return '';
        }

        return __(':used used, :held booked, :left left to book, of :count.', [
            'used' => $pack->sessionsUsed(),
            'held' => $pack->sessionsHeld(),
            'left' => $pack->sessionsLeftToBook(),
            'count' => $pack->sessions_count,
        ]);
    }
}
