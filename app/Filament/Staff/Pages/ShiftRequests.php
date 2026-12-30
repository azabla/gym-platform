<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Enums\RequestStatus;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Filament\Staff\Actions\AskForTimeOffAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\LeaveTexts;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Filament\Staff\Widgets\Shifts\SwapsTable;
use BackedEnum;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What staff ask of each other about shifts (ADR 0085): time off, their own
 * and what waits for the owners and managers who answer it.
 */
class ShiftRequests extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandRaised;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Requests';

    protected static ?string $slug = 'shift-requests';

    protected ?string $subheading = 'Time off and swaps staff asked for. The rota changes only once an owner or manager approves.';

    public static function canAccess(): bool
    {
        return Gate::allows('viewOwn', Shift::class);
    }

    public static function getNavigationBadge(): ?string
    {
        if (! self::canAccess()) {
            return null;
        }

        $staff = app(CurrentStaff::class)->get();
        $waiting = LeaveRequest::query()->waiting()->toAnswerBy($staff)->count()
            + ShiftSwap::query()->waitingFor($staff, CarbonImmutable::now())->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
            Livewire::make(SwapsTable::class)->visible(fn (): bool => SwapsTable::canView()),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [AskForTimeOffAction::make()];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedSun, __('No time off asked for'), __('Time off you ask for shows here, and what the staff you manage ask for.'))
            ->heading(__('Time off'))
            ->query(fn (): Builder => LeaveRequest::query()->seenBy(app(CurrentStaff::class)->get()))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['staff.user', 'answeredBy.user'])
                ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [RequestStatus::Waiting->value])
                ->orderByDesc('id'))
            ->columns([
                TextColumn::make('staff.user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (LeaveRequest $record): string => Badges::label($record->staff?->role)),
                TextColumn::make('days')->label(__('Days'))
                    ->state(fn (LeaveRequest $record): string => LeaveTexts::days($record->starts_on, $record->ends_on))
                    ->description(fn (LeaveRequest $record): ?string => $record->reason)
                    ->wrap(),
                TextColumn::make('kind')->label(__('Kind'))
                    ->formatStateUsing(fn (LeaveRequest $record): string => $record->kind === null ? '' : __($record->kind->label())),
                Tables::badge('status', __('Status')),
                TextColumn::make('answer')->label(__('Answer'))
                    ->state(fn (LeaveRequest $record): ?string => $record->answeredBy?->user?->name)
                    ->description(fn (LeaveRequest $record): ?string => $record->answer_note)
                    ->placeholder('–')
                    ->wrap(),
                TextColumn::make('created_at')->label(__('Asked'))
                    ->formatStateUsing(Dates::asDateTime(app(CurrentOrganization::class)->get()->timezone))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(fn (): array => Badges::options(RequestStatus::class)),
            ])
            ->recordActions([
                $this->approveAction(),
                $this->refuseAction(),
                Action::make('withdraw')->label(__('Take back'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
                    ->modalDescription(__('Nobody answers it any more. You can ask again.'))
                    ->visible(fn (LeaveRequest $record): bool => $record->status === RequestStatus::Waiting && Gate::allows('withdrawLeave', $record))
                    ->action(fn (LeaveRequest $record, Action $action) => $this->answer($action, fn () => $record->withdraw(), __('Taken back.'))),
            ]);
    }

    private function approveAction(): Action
    {
        return Action::make('approve')->label(__('Approve'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedSun)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (LeaveRequest $record): string => __('Time off for :name', ['name' => (string) $record->staff?->user?->name]))
            ->modalDescription(fn (LeaveRequest $record): string => implode(' · ', array_filter([$record->kind === null ? null : __($record->kind->label()), LeaveTexts::days($record->starts_on, $record->ends_on), $record->reason])))
            ->modalSubmitActionLabel(__('Approve'))
            ->visible(fn (LeaveRequest $record): bool => $this->mayAnswer($record))
            ->schema([
                TextEntry::make('facts')->label(__('What it means'))
                    ->hiddenLabel()
                    ->listWithLineBreaks()
                    ->state(fn (LeaveRequest $record): array => LeaveTexts::forWhoeverAnswers($record)),
            ])
            ->action(fn (LeaveRequest $record, Action $action) => $this->answer($action, fn () => $record->approve(app(CurrentStaff::class)->get(), CarbonImmutable::now()), __('Approved. They are told.')));
    }

    private function refuseAction(): Action
    {
        return Action::make('refuse')->label(__('Refuse'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->modalIcon(Heroicon::OutlinedXMark)
            ->modalWidth(Width::Large)
            ->modalDescription(__('Their shifts stay as they are, and they are told.'))
            ->modalSubmitActionLabel(__('Refuse'))
            ->visible(fn (LeaveRequest $record): bool => $this->mayAnswer($record))
            ->schema([
                TextInput::make('note')->label(__('Why'))->maxLength(200)->placeholder(__('Two others are off that week'))->helperText(__('They see it.')),
            ])
            ->action(fn (LeaveRequest $record, array $data, Action $action) => $this->answer($action, fn () => $record->refuse($data['note'] ?? null, app(CurrentStaff::class)->get(), CarbonImmutable::now()), __('Refused. They are told.')));
    }

    private function mayAnswer(LeaveRequest $request): bool
    {
        return $request->status === RequestStatus::Waiting && Gate::allows('answerLeave', $request);
    }

    private function answer(Action $action, callable $answer, string $done): void
    {
        try {
            $answer();
        } catch (DomainException $refusal) {
            Refusals::halt($action, $refusal);
        }

        Notification::make()->success()->title($done)->send();
    }
}
