<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Shifts;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\SwapTexts;
use App\Filament\Staff\Support\Tables;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Swaps of shifts on the Requests page (ADR 0085): the ones a staff member
 * asked for or is asked, and the ones to approve.
 */
class SwapsTable extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Gate::allows('viewOwn', Shift::class) && app(CurrentStaff::class)->get()->role !== StaffRole::Trainer;
    }

    public function table(Table $table): Table
    {
        $timezone = app(CurrentOrganization::class)->get()->timezone;

        return Tables::standard($table, Heroicon::OutlinedArrowsRightLeft, __('No swaps'), __('Ask from one of your shifts on My shifts. What colleagues ask you shows here too.'))
            ->heading(__('Swaps'))
            ->query(fn (): Builder => ShiftSwap::query()->seenBy(app(CurrentStaff::class)->get(), CarbonImmutable::now()))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['staff.user', 'staff.branches', 'colleague.user', 'colleague.branches', 'answeredBy.user', 'branch', 'backBranch', 'shift', 'backShift'])
                ->orderByRaw('CASE WHEN status IN (?, ?) AND starts_at > ? THEN 0 ELSE 1 END', [SwapStatus::Asked->value, SwapStatus::Accepted->value, CarbonImmutable::now()->utc()])
                ->orderByDesc('id'))
            ->columns([
                TextColumn::make('staff.user.name')->label(__('Asked by'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ShiftSwap $record): ?string => $record->note),
                TextColumn::make('offered')->label(__('Shift'))
                    ->state(fn (ShiftSwap $record): string => SwapTexts::offered($record, $timezone))
                    ->wrap(),
                TextColumn::make('colleague.user.name')->label(__('Colleague'))->placeholder(__('Everyone')),
                TextColumn::make('in_return')->label(__('In return'))
                    ->state(fn (ShiftSwap $record): ?string => SwapTexts::inReturn($record, $timezone))
                    ->placeholder('–')
                    ->wrap(),
                TextColumn::make('standing')->label(__('Status'))
                    ->badge()
                    ->state(fn (ShiftSwap $record): string => Badges::label($record->statusOn(CarbonImmutable::now())))
                    ->color(fn (ShiftSwap $record): string => Badges::color($record->statusOn(CarbonImmutable::now())))
                    ->description(fn (ShiftSwap $record): ?string => implode(': ', array_filter([$record->answeredBy?->user?->name, $record->answer_note])) ?: null),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(fn (): array => ['open' => __('Waiting')] + array_diff_key(Badges::options(SwapStatus::class), array_flip(['asked', 'accepted', 'lapsed'])))
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        blank($data['value'] ?? null) => $query,
                        $data['value'] === 'open' => $query->whereIn('id', ShiftSwap::query()->open(CarbonImmutable::now())->select('id')),
                        default => $query->where('status', (string) $data['value']),
                    }),
            ])
            ->recordActions([
                $this->answerAction('accept', __('Agree'), Heroicon::OutlinedCheck, 'success', 'acceptSwap', [SwapStatus::Asked])
                    ->label(fn (ShiftSwap $record): string => $record->is_for_everyone ? __('Take it') : __('Agree'))
                    ->modalSubmitActionLabel(fn (ShiftSwap $record): string => $record->is_for_everyone ? __('Take it') : __('Agree'))
                    ->modalDescription(__('An owner or manager approves it next. Until then nothing changes.'))
                    ->action(fn (ShiftSwap $record, Action $action) => $this->answer($action, fn () => $record->accept(app(CurrentStaff::class)->get(), CarbonImmutable::now()), __('Agreed. It waits for approval now.'))),
                $this->answerAction('decline', __('Decline'), Heroicon::OutlinedXMark, 'danger', 'declineSwap', SwapStatus::OPEN)
                    ->modalDescription(__('Your shifts stay as they are, and your colleague is told.'))
                    ->action(fn (ShiftSwap $record, Action $action) => $this->answer($action, fn () => $record->decline(), __('Declined.'))),
                $this->answerAction('approve', __('Approve'), Heroicon::OutlinedCheck, 'success', 'approveSwap', [SwapStatus::Accepted])
                    ->modalDescription(__('The rota changes, and both are told.'))
                    ->schema([
                        TextEntry::make('changes')->label(__('What changes'))->hiddenLabel()->listWithLineBreaks()->state(fn (ShiftSwap $record): array => SwapTexts::whatChanges($record, $timezone)),
                    ])
                    ->action(fn (ShiftSwap $record, Action $action) => $this->answer($action, fn () => $record->approve(app(CurrentStaff::class)->get(), CarbonImmutable::now()), __('Approved. They are told.'))),
                $this->answerAction('refuse', __('Refuse'), Heroicon::OutlinedXMark, 'danger', 'approveSwap', [SwapStatus::Accepted])
                    ->modalDescription(__('Their shifts stay as they are, and they are told.'))
                    ->schema([
                        TextInput::make('note')->label(__('Why'))->maxLength(200)->helperText(__('They see it.')),
                    ])
                    ->action(fn (ShiftSwap $record, array $data, Action $action) => $this->answer($action, fn () => $record->refuse($data['note'] ?? null, app(CurrentStaff::class)->get(), CarbonImmutable::now()), __('Refused. They are told.'))),
                $this->answerAction('withdraw', __('Take back'), Heroicon::OutlinedArrowUturnLeft, 'gray', 'withdrawSwap', SwapStatus::OPEN)
                    ->modalDescription(__('The shift stays yours. You can ask again.'))
                    ->action(fn (ShiftSwap $record, Action $action) => $this->answer($action, fn () => $record->withdraw(), __('Taken back.'))),
            ]);
    }

    /**
     * @param  list<SwapStatus>  $while  the statuses it is offered in
     */
    private function answerAction(string $name, string $label, Heroicon $icon, string $color, string $ability, array $while): Action
    {
        return Action::make($name)->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->modalIcon($icon)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel($label)
            ->visible(fn (ShiftSwap $record): bool => in_array($record->statusOn(CarbonImmutable::now()), $while, true) && Gate::allows($ability, $record));
    }

    private function answer(Action $action, callable $answer, string $done): void
    {
        try {
            $answer();
        } catch (ShiftRefused $refusal) {
            Refusals::halt($action, $refusal);
        }

        Notification::make()->success()->title($done)->send();
    }
}
