<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingExpenses;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\RepeatingExpenses\Pages\ListRepeatingExpenses;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Tables;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Expenses the gym pays every month, such as rent and salaries (ADR 0047):
 * each is recorded by itself on its day, until it ends or is stopped.
 */
class RepeatingExpenseResource extends Resource
{
    protected static ?string $model = RepeatingExpense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 5;

    public static function getModelLabel(): string
    {
        return __('repeating expense');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Repeating expenses');
    }

    public static function getNavigationLabel(): string
    {
        return __('Repeating expenses');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedArrowPath, __('No repeating expenses'), __('Set up rent, salaries and other monthly costs with New repeating expense; each is recorded by itself on its day.'))
            ->defaultSort('day_of_month')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['category', 'branch']))
            ->columns([
                TextColumn::make('category')->label(__('Category'))->state(fn (RepeatingExpense $record): string => $record->category->displayName())->badge()->color('primary'),
                Tables::money('amount', fn (RepeatingExpense $record): Money => $record->amount, __('Every month')),
                TextColumn::make('day_of_month')->label(__('Day of the month'))->sortable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->placeholder(__('The whole gym')),
                TextColumn::make('payee')->label(__('Paid to'))->placeholder(__('None')),
                TextColumn::make('next')
                    ->label(__('Next'))
                    ->state(fn (RepeatingExpense $record): string => ($next = $record->nextOn(self::today())) === null ? '—' : Dates::short($next)),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->state(fn (RepeatingExpense $record): string => self::statusOf($record))
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'running' => __('Running'),
                        'stopped' => __('Stopped'),
                        default => __('Ended'),
                    })
                    ->badge()
                    ->color(fn (string $state): string => $state === 'running' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))->native(false)
                    ->options(['running' => __('Running'), 'stopped' => __('Stopped')])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'running' => $query->whereNull('stopped_at'),
                        'stopped' => $query->whereNotNull('stopped_at'),
                        default => $query,
                    }),
                SelectFilter::make('category')->label(__('Category'))->native(false)
                    ->options(fn (): array => ExpenseCategory::query()->withTrashed()->orderBy('id')->get()->mapWithKeys(fn (ExpenseCategory $category): array => [(int) $category->getKey() => $category->displayName()])->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('expense_category_id', (int) $data['value']) : $query),
            ])
            ->recordActions([
                self::changeAction(),
                self::stopAction(),
            ]);
    }

    /**
     * @return Builder<RepeatingExpense>
     */
    public static function getEloquentQuery(): Builder
    {
        return RepeatingExpense::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRepeatingExpenses::route('/'),
        ];
    }

    public static function startAction(): Action
    {
        return Action::make('start')
            ->label(__('New repeating expense'))
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => Gate::allows('create', RepeatingExpense::class))
            ->modalIcon(Heroicon::OutlinedArrowPath)
            ->modalHeading(__('New repeating expense'))
            ->modalDescription(__('Recorded by itself every month on its day, from 06:00, until it ends or you stop it.'))
            ->fillForm(fn (): array => ['starts_on' => self::today()->toDateString(), 'method' => PaymentMethod::BankTransfer->value, 'day_of_month' => min(28, self::today()->day)])
            ->schema([
                Section::make()->columns(['default' => 1, 'md' => 2])->schema([
                    Select::make('expense_category_id')->label(__('Category'))->native(false)->required()
                        ->options(fn (): array => ExpenseCategory::query()->orderBy('id')->get()->mapWithKeys(fn (ExpenseCategory $category): array => [(int) $category->getKey() => $category->displayName()])->all()),
                    TextInput::make('amount')->label(__('Every month'))->prefix('ETB')->placeholder('15,000')->required()->rules([new ValidMoneyAmount]),
                    Select::make('branch')->label(__('Branch'))->native(false)->required()->options(fn (): array => self::branchOptions()),
                    Select::make('method')->label(__('Paid by'))->native(false)->required()
                        ->options(fn (): array => collect(PaymentMethod::forTheDesk())->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => Badges::label($method)])->all()),
                    TextInput::make('day_of_month')->label(__('Day of the month'))->integer()->minValue(1)->maxValue(28)->required()->helperText(__('From 1 to 28, so it comes every month.')),
                    DatePicker::make('starts_on')->label(__('From'))->native(false)->displayFormat('j M Y')->required(),
                    DatePicker::make('ends_on')->label(__('Until'))->native(false)->displayFormat('j M Y')->afterOrEqual('starts_on')->helperText(__('Optional: leave empty to repeat until stopped.')),
                    TextInput::make('payee')->label(__('Paid to'))->placeholder(__('Ato Kebede (landlord)'))->maxLength(255),
                    Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(1000)->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    RepeatingExpense::start(
                        app(CurrentStaff::class)->get(),
                        ExpenseCategory::query()->findOrFail((int) $data['expense_category_id']),
                        Money::of((string) $data['amount']),
                        PaymentMethod::from((string) $data['method']),
                        $data['branch'] === 'gym' ? null : Branch::query()->findOrFail((int) $data['branch']),
                        (int) $data['day_of_month'],
                        CarbonImmutable::parse((string) $data['starts_on']),
                        filled($data['ends_on'] ?? null) ? CarbonImmutable::parse((string) $data['ends_on']) : null,
                        isset($data['payee']) ? (string) $data['payee'] : null,
                        isset($data['note']) ? (string) $data['note'] : null,
                    );
                } catch (ExpenseRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('Repeating expense started.'))->send();
            });
    }

    private static function changeAction(): Action
    {
        return Action::make('change')
            ->label(__('Change'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (RepeatingExpense $record): bool => $record->stopped_at === null && Gate::allows('update', $record))
            ->modalDescription(__('From next month; what was already recorded stays as it was.'))
            ->fillForm(fn (RepeatingExpense $record): array => ['amount' => $record->amount->toDecimal(), 'payee' => $record->payee, 'note' => $record->note])
            ->schema([
                TextInput::make('amount')->label(__('Every month'))->prefix('ETB')->required()->rules([new ValidMoneyAmount]),
                TextInput::make('payee')->label(__('Paid to'))->maxLength(255),
                Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(1000),
            ])
            ->action(function (RepeatingExpense $record, array $data, Action $action): void {
                try {
                    $record->change(app(CurrentStaff::class)->get(), Money::of((string) $data['amount']), $data['payee'] ?? null, $data['note'] ?? null);
                } catch (ExpenseRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('Repeating expense changed.'))->send();
            });
    }

    private static function stopAction(): Action
    {
        return Action::make('stop')
            ->label(__('Stop'))
            ->icon(Heroicon::OutlinedStopCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('Nothing more is recorded. What was already recorded stays.'))
            ->visible(fn (RepeatingExpense $record): bool => $record->stopped_at === null && Gate::allows('update', $record))
            ->action(function (RepeatingExpense $record): void {
                $record->stop(app(CurrentStaff::class)->get());

                Notification::make()->success()->title(__('Repeating expense stopped.'))->send();
            });
    }

    private static function statusOf(RepeatingExpense $repeating): string
    {
        return match (true) {
            $repeating->stopped_at !== null => 'stopped',
            $repeating->ends_on !== null && $repeating->ends_on->lessThan(self::today()) => 'ended',
            default => 'running',
        };
    }

    /**
     * @return array<int|string, string>
     */
    private static function branchOptions(): array
    {
        $staff = app(CurrentStaff::class)->get();
        $options = in_array($staff->role, Expense::ROLES_FOR_THE_WHOLE_GYM, true) ? ['gym' => __('The whole gym')] : [];

        foreach ($staff->branchesWorkedAt() as $branch) {
            $options[(int) $branch->getKey()] = (string) $branch->name;
        }

        return $options;
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
