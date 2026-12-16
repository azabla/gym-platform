<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingInvoices;

use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use App\Filament\Staff\Actions\RaiseInvoiceAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\RepeatingInvoices\Pages\ListRepeatingInvoices;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Invoices raised again every month or week, such as a locker (ADR 0072):
 * each run is raised by itself at 08:00 on its day, until stopped.
 */
class RepeatingInvoiceResource extends Resource
{
    protected static ?string $model = RepeatingInvoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('repeating invoice');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Repeating invoices');
    }

    public static function getNavigationLabel(): string
    {
        return __('Repeating invoices');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedArrowPathRoundedSquare, __('No repeating invoices'), __('Raise an invoice from a member\'s page and turn on Repeat to charge them every month or week.'))
            ->defaultSort('next_run_at')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'branch'])->withCount('invoices'))
            ->columns([
                TextColumn::make('member.full_name')->label(__('Member'))
                    ->weight('semibold')
                    ->searchable(['first_name', 'last_name'])
                    ->url(fn (RepeatingInvoice $record): ?string => MemberResource::canView($record->member) ? MemberResource::getUrl('view', ['record' => $record->member_id]) : null),
                TextColumn::make('for')->label(__('What it is for'))
                    ->state(fn (RepeatingInvoice $record): string => implode(', ', array_map(fn (array $line): string => $line['quantity'] > 1 ? "{$line['description']} × {$line['quantity']}" : $line['description'], $record->lines)))
                    ->limit(40),
                Tables::money('total', fn (RepeatingInvoice $record): Money => $record->total, __('Each time')),
                TextColumn::make('repeats')->label(__('Repeats'))
                    ->state(fn (RepeatingInvoice $record): string => self::describe($record->frequency, $record->day)),
                TextColumn::make('next_run_at')->label(__('Next'))
                    ->state(fn (RepeatingInvoice $record): string => $record->next_run_at === null ? '—' : Dates::short($record->next_run_at))
                    ->sortable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                TextColumn::make('invoices_count')->label(__('Raised'))
                    ->url(fn (RepeatingInvoice $record): string => InvoiceResource::getUrl('index', ['filters' => ['repeating' => ['value' => $record->id]]]))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label(__('Status'))
                    ->state(fn (RepeatingInvoice $record): string => $record->next_run_at === null ? 'stopped' : 'running')
                    ->formatStateUsing(fn (string $state): string => $state === 'running' ? __('Running') : __('Stopped'))
                    ->badge()
                    ->color(fn (string $state): string => $state === 'running' ? 'success' : 'gray')
                    ->tooltip(fn (RepeatingInvoice $record): ?string => $record->stop_reason),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->native(false)
                    ->options(['running' => __('Running'), 'stopped' => __('Stopped')])
                    ->default('running')
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'running' => $query->whereNull('stopped_at')->whereNotNull('next_run_at'),
                        'stopped' => $query->where(fn (Builder $query): Builder => $query->whereNotNull('stopped_at')->orWhereNull('next_run_at')),
                        default => $query,
                    }),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::onlyTheirBranches($query)),
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
            ])
            ->recordActions([
                self::changeAction(),
                self::stopAction(),
            ]);
    }

    /**
     * @return Builder<RepeatingInvoice>
     */
    public static function getEloquentQuery(): Builder
    {
        return RepeatingInvoice::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRepeatingInvoices::route('/'),
        ];
    }

    /**
     * "every month on day 1" or "every Monday".
     */
    public static function describe(string $frequency, int $day): string
    {
        return $frequency === Repetition::WEEKLY
            ? __('every :weekday', ['weekday' => Dates::weekday($day)])
            : __('every month on day :day', ['day' => $day]);
    }

    /**
     * How often and on which day; raised at 08:00.
     *
     * @return list<Select>
     */
    public static function whenFields(): array
    {
        return [
            Select::make('frequency')->label(__('Repeats'))
                ->required()
                ->native(false)
                ->live()
                ->default(Repetition::MONTHLY)
                ->options([Repetition::MONTHLY => __('Every month'), Repetition::WEEKLY => __('Every week')]),
            Select::make('day')->label(fn (Get $get): string => $get('frequency') === Repetition::WEEKLY ? __('Weekday') : __('Day of the month'))
                ->required()
                ->native(false)
                ->options(fn (Get $get): array => $get('frequency') === Repetition::WEEKLY
                    ? array_combine(range(1, 7), array_map(Dates::weekday(...), range(1, 7)))
                    : array_combine(range(1, 28), array_map('strval', range(1, 28))))
                ->helperText(fn (Get $get): ?string => $get('frequency') === Repetition::WEEKLY ? null : __('From 1 to 28, so it comes every month.')),
        ];
    }

    /**
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private static function onlyTheirBranches(Builder $query): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? $query : $query->whereKey($branchIds);
    }

    private static function changeAction(): Action
    {
        return Action::make('change')
            ->label(__('Change'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::FourExtraLarge)
            ->modalDescription(__('From the next invoice; those already raised stay as they are.'))
            ->visible(fn (RepeatingInvoice $record): bool => $record->next_run_at !== null && Gate::allows('update', $record))
            ->fillForm(fn (RepeatingInvoice $record): array => [
                'lines' => array_map(fn (array $line): array => [
                    'charge_id' => $line['charge_id'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => Money::ofMinor($line['unit_price_minor'], $record->total->currency)->toDecimal(),
                ], $record->lines),
                'frequency' => $record->frequency,
                'day' => $record->day,
                'due_after_days' => $record->due_after_days,
                'note' => $record->note,
            ])
            ->schema([
                RaiseInvoiceAction::linesSection(),
                Section::make(__('When it repeats'))
                    ->description(__('Raised by itself at 08:00 on its day, in the gym\'s time zone.'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            ...self::whenFields(),
                            TextInput::make('due_after_days')->label(__('Days to pay'))
                                ->integer()
                                ->required()
                                ->minValue(0)
                                ->maxValue(RepeatingInvoice::MOST_DUE_AFTER_DAYS)
                                ->suffix(__('days')),
                        ]),
                        Textarea::make('note')->label(__('Note'))
                            ->maxLength(500)
                            ->rows(2)
                            ->placeholder(__('Shown to the member with the invoice')),
                    ]),
            ])
            ->action(function (RepeatingInvoice $record, array $data, Action $action): void {
                $frequency = (string) $data['frequency'];
                $day = (int) $data['day'];

                try {
                    $record->change(app(CurrentStaff::class)->get(), [
                        'lines' => RaiseInvoiceAction::linesFrom($data['lines'] ?? []),
                        'due_after_days' => (int) $data['due_after_days'],
                        'note' => $data['note'] ?? null,
                        ...($frequency === $record->frequency && $day === $record->day ? [] : [
                            'repetition' => new Repetition($frequency, $day, $record->time, $record->repetition()->timezone, $record->starts_on->toDateString()),
                        ]),
                    ]);
                } catch (InvoiceRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Repeating invoice changed.'))->send();
            });
    }

    private static function stopAction(): Action
    {
        return Action::make('stop')
            ->label(__('Stop'))
            ->icon(Heroicon::OutlinedStopCircle)
            ->modalIcon(Heroicon::OutlinedStopCircle)
            ->color('danger')
            ->modalDescription(fn (RepeatingInvoice $record): string => __('No more invoices are raised to :name. Those raised stay, and are still owed.', ['name' => $record->member->full_name]))
            ->visible(fn (RepeatingInvoice $record): bool => Gate::allows('stop', $record) && $record->next_run_at !== null)
            ->schema([
                TextInput::make('reason')->label(__('Why'))
                    ->maxLength(200)
                    ->placeholder(__('Gave the locker back')),
            ])
            ->action(function (RepeatingInvoice $record, array $data): void {
                $record->stop(app(CurrentStaff::class)->get(), $data['reason'] ?? null);

                Notification::make()->success()->title(__('Repeating invoice stopped.'))->send();
            });
    }
}
