<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Expenses;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Concerns\ShowsGymTime;
use App\Filament\Staff\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Staff\Resources\Expenses\Pages\ViewExpense;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Tables;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;
use UnitEnum;

/**
 * What the gym spends (ADR 0047): owners and accountants record and see every
 * expense, managers their branches'. A mistake is voided with a reason. The
 * receipt, if any, opens through a link that works for a few minutes.
 */
class ExpenseResource extends Resource
{
    use ShowsGymTime;

    protected static ?string $model = Expense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 4;

    public static function getModelLabel(): string
    {
        return __('expense');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Expenses');
    }

    public static function getNavigationLabel(): string
    {
        return __('Expenses');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedReceiptRefund, __('No expenses here'), __('Record what the gym spends with Record expense, or change the filters.'))
            ->defaultSort('paid_on', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['category', 'branch', 'recordedBy.user']))
            ->description(fn (HasTable $livewire): string => self::totalsLine($livewire->getFilteredTableQuery()))
            ->searchPlaceholder(__('Who was paid, reference or note'))
            ->columns([
                TextColumn::make('paid_on')->label(__('Paid on'))->formatStateUsing(Dates::asDate())->sortable(),
                TextColumn::make('category')
                    ->label(__('Category'))
                    ->state(fn (Expense $record): string => $record->category->displayName())
                    ->badge()
                    ->color('primary'),
                Tables::money('amount', fn (Expense $record): Money => $record->amount)
                    ->color(fn (Expense $record): string => $record->voided_at === null ? 'danger' : 'gray')
                    ->extraAttributes(fn (Expense $record): array => ['class' => 'tabular-nums'.($record->voided_at !== null ? ' line-through' : '')])
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('amount_minor', $direction)),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->placeholder(__('The whole gym')),
                Tables::badge('method'),
                IconColumn::make('from_drawer')->label(__('From the drawer'))->boolean()->trueIcon(Heroicon::OutlinedInboxArrowDown)->falseIcon(null)->toggleable(),
                TextColumn::make('payee')->label(__('Paid to'))->placeholder(fn (Expense $record): string => $record->staffPayText() ?? __('None'))->searchable(['payee', 'reference', 'note']),
                IconColumn::make('receipt_path')->label(__('Receipt'))->boolean()->state(fn (Expense $record): bool => $record->receipt_path !== null)->toggleable(),
                TextColumn::make('recordedBy.user.name')->label(__('Recorded by'))->placeholder(__('Repeating'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('voided_at')->label(__('Voided'))->formatStateUsing(Dates::asDate(self::gymTimezone()))->badge()->color('danger')->placeholder(__('No'))->toggleable(),
            ])
            ->filters([
                Tables::dateRange('paid_on', 'paid_on', __('Paid')),
                SelectFilter::make('category')->label(__('Category'))->native(false)->multiple()
                    ->options(fn (): array => self::categoryOptions(withArchived: true))
                    ->query(fn (Builder $query, array $data): Builder => ($data['values'] ?? []) === [] ? $query : $query->whereIn('expense_category_id', $data['values'])),
                SelectFilter::make('branch')->label(__('Branch'))->native(false)
                    ->options(fn (): array => self::branchOptions())
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'gym' => $query->whereNull('branch_id'),
                        default => $query->where('branch_id', (int) $data['value']),
                    }),
                SelectFilter::make('method')->label(__('Method'))->native(false)->options(Badges::options(PaymentMethod::class)),
                SelectFilter::make('recorded_by')->label(__('Recorded by'))->native(false)
                    ->options(fn (): array => Staff::query()->withTrashed()->with('user')->get()->mapWithKeys(fn (Staff $staff): array => [$staff->id => (string) $staff->user?->name])->sort()->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('recorded_by_staff_id', (int) $data['value']) : $query),
                TernaryFilter::make('from_drawer')->label(__('From the drawer'))->native(false),
                TernaryFilter::make('voided')->label(__('Voided'))->native(false)
                    ->attribute('voided_at')
                    ->nullable()
                    ->placeholder(__('Voided or not'))
                    ->trueLabel(__('Only voided'))
                    ->falseLabel(__('Not voided')),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Expense'))
                ->icon(Heroicon::OutlinedReceiptRefund)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('amount')->label(__('Amount'))->state(fn (Expense $record): string => $record->amount->format())->weight(FontWeight::Bold)->size('lg'),
                    TextEntry::make('category')->label(__('Category'))->state(fn (Expense $record): string => $record->category->displayName())->badge()->color('primary'),
                    TextEntry::make('paid_on')->label(__('Paid on'))->formatStateUsing(Dates::asDate()),
                    TextEntry::make('branch.name')->label(__('Branch'))->placeholder(__('The whole gym')),
                    TextEntry::make('method')->label(__('Method'))->badge()->formatStateUsing(fn (PaymentMethod $state): string => Badges::label($state)),
                    TextEntry::make('payee')->label(__('Paid to'))->placeholder(fn (Expense $record): string => $record->staffPayText() ?? __('None')),
                    TextEntry::make('reference')->label(__('Reference'))->placeholder(__('None'))->copyable(),
                    TextEntry::make('recordedBy.user.name')->label(__('Recorded by'))->placeholder(__('Repeating')),
                    TextEntry::make('note')->label(__('Note'))->placeholder(__('None'))->columnSpanFull(),
                    TextEntry::make('receipt')
                        ->label(__('Receipt'))
                        ->state(fn (Expense $record): string => $record->receipt_path === null ? __('None') : __('Open the receipt'))
                        ->url(fn (Expense $record): ?string => app(ExpenseReceipt::class)->urlFor($record), shouldOpenInNewTab: true)
                        ->icon(Heroicon::OutlinedPaperClip),
                    TextEntry::make('void_reason')
                        ->label(__('Why it was voided'))
                        ->columnSpanFull()
                        ->color('danger')
                        ->visible(fn (Expense $record): bool => $record->voided_at !== null),
                ]),
            ActivityHistory::section(),
        ]);
    }

    /**
     * @return Builder<Expense>
     */
    public static function getEloquentQuery(): Builder
    {
        return Expense::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExpenses::route('/'),
            'view' => ViewExpense::route('/{record}'),
        ];
    }

    /**
     * Record what was spent, with a summary line as it is filled in.
     */
    public static function recordAction(): Action
    {
        return Action::make('record')
            ->label(__('Record expense'))
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => Gate::allows('create', Expense::class))
            ->modalIcon(Heroicon::OutlinedReceiptRefund)
            ->modalHeading(__('Record expense'))
            ->modalDescription(fn (): string => self::paysOnlyFromTheDrawer()
                ? __('Cash you paid today from your own drawer. It comes off your next cash count.')
                : __('What the gym paid, for what and when. A mistake can be voided later, never changed.'))
            ->modalSubmitActionLabel(__('Record expense'))
            ->fillForm(fn (): array => [
                'paid_on' => app(CurrentOrganization::class)->get()->today()->toDateString(),
                'method' => PaymentMethod::Cash->value,
                'branch' => self::defaultBranch(),
                'from_drawer' => true,
            ])
            ->schema([
                Section::make()->columns(['default' => 1, 'md' => 2])->schema([
                    Select::make('expense_category_id')->label(__('Category'))->options(fn (): array => self::categoryOptions(withArchived: false))->native(false)->searchable()->required()->live(),
                    TextInput::make('amount')->label(__('Amount'))->prefix('ETB')->placeholder('15,000')->required()->live(onBlur: true)->rules([new ValidMoneyAmount]),
                    Select::make('branch')->label(__('Branch'))->options(fn (): array => self::branchOptions())->native(false)->required()->live(),
                    DatePicker::make('paid_on')->label(__('Paid on'))->hint(Dates::otherCalendarHint())->native(false)->displayFormat('j M Y')->required()
                        ->hidden(fn (): bool => self::paysOnlyFromTheDrawer())
                        ->maxDate(fn (): string => app(CurrentOrganization::class)->get()->today()->toDateString()),
                    Select::make('method')->label(__('Paid by'))->options(fn (): array => collect(PaymentMethod::forTheDesk())->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => Badges::label($method)])->all())->native(false)->required()->live()
                        ->hidden(fn (): bool => self::paysOnlyFromTheDrawer()),
                    Toggle::make('from_drawer')->label(__('Paid from the drawer'))
                        ->helperText(fn (Get $get): ?string => self::drawerLineOf($get))
                        ->visible(fn (Get $get): bool => self::mayComeFromTheDrawer($get))
                        ->disabled(fn (): bool => self::paysOnlyFromTheDrawer())
                        ->live()
                        ->columnSpanFull(),
                    TextInput::make('payee')->label(__('Paid to'))->placeholder(__('Ethiopian Electric Utility'))->maxLength(255),
                    TextInput::make('reference')->label(__('Reference'))->placeholder('FT26332ABCDE')->maxLength(100)
                        ->hidden(fn (): bool => self::paysOnlyFromTheDrawer()),
                    Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(1000),
                    FileUpload::make('receipt')
                        ->label(__('Receipt'))
                        ->acceptedFileTypes(array_keys(ExpenseReceipt::TYPES))
                        ->maxSize(intdiv(ExpenseReceipt::MAX_BYTES, 1024))
                        ->storeFiles(false)
                        ->helperText(__('Optional: a photo or PDF, up to 5 MB.'))
                        ->columnSpanFull(),
                    TextEntry::make('summary')->label(__('Summary'))->icon(Heroicon::OutlinedInformationCircle)->color('gray')->columnSpanFull()
                        ->state(fn (Get $get): string => self::summaryOf($get)),
                ]),
            ])
            ->action(function (array $data, Action $action): void {
                if (self::paysOnlyFromTheDrawer()) {
                    $data = [...$data, 'method' => PaymentMethod::Cash->value, 'paid_on' => app(CurrentOrganization::class)->get()->today()->toDateString(), 'from_drawer' => true];
                }

                try {
                    $expense = Expense::record(
                        app(CurrentStaff::class)->get(),
                        ExpenseCategory::query()->findOrFail((int) $data['expense_category_id']),
                        Money::of((string) $data['amount']),
                        CarbonImmutable::parse((string) $data['paid_on']),
                        PaymentMethod::from((string) $data['method']),
                        $data['branch'] === 'gym' ? null : Branch::query()->findOrFail((int) $data['branch']),
                        isset($data['payee']) ? (string) $data['payee'] : null,
                        isset($data['reference']) ? (string) $data['reference'] : null,
                        isset($data['note']) ? (string) $data['note'] : null,
                        fromDrawer: ($data['from_drawer'] ?? false) === true && $data['method'] === PaymentMethod::Cash->value && $data['branch'] !== 'gym',
                    );

                    if (($data['receipt'] ?? null) instanceof TemporaryUploadedFile) {
                        app(ExpenseReceipt::class)->attach($expense, (string) file_get_contents($data['receipt']->getRealPath()));
                    }
                } catch (ExpenseRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('Expense recorded.'))->send();
            });
    }

    /**
     * Whether the staff member records only cash from their own drawer, as
     * receptionists do (ADR 0068).
     */
    private static function paysOnlyFromTheDrawer(): bool
    {
        return app(CurrentStaff::class)->get()->role === StaffRole::Receptionist;
    }

    /**
     * Whether the expense on the form can be paid from the drawer: cash at
     * a branch (ADR 0067).
     */
    private static function mayComeFromTheDrawer(Get $get): bool
    {
        return $get('method') === PaymentMethod::Cash->value && filled($get('branch')) && $get('branch') !== 'gym';
    }

    /**
     * "Your drawer at Main should hold 2,300.00 ETB now.", with a warning
     * when the expense is more than that.
     */
    private static function drawerLineOf(Get $get): ?string
    {
        if (! self::mayComeFromTheDrawer($get) || ! $get('from_drawer')) {
            return null;
        }

        $branch = Branch::query()->find((int) $get('branch'));

        if ($branch === null) {
            return null;
        }

        $holds = CashCount::expectedFor(app(CurrentStaff::class)->get(), $branch);
        $line = __('Your drawer at :branch should hold :amount now.', ['branch' => $branch->name, 'amount' => $holds->format()]);

        try {
            $amount = Money::of((string) $get('amount'));
        } catch (Throwable) {
            return $line;
        }

        return $amount->isGreaterThan($holds) ? $line.' '.__('This is more than that; the count will show it short.') : $line;
    }

    public static function voidAction(): Action
    {
        return Action::make('void')
            ->label(__('Void'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->visible(fn (Expense $record): bool => $record->voided_at === null && $record->staff_pay_kind === null && Gate::allows('void', $record))
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalHeading(__('Void this expense?'))
            ->modalDescription(fn (Expense $record): string => __(':amount for :category stays listed, but no longer counts towards what was spent.', ['amount' => $record->amount->format(), 'category' => $record->category->displayName()]))
            ->schema([
                Textarea::make('reason')->label(__('Why'))->placeholder(__('Recorded twice.'))->required()->maxLength(1000),
            ])
            ->action(function (Expense $record, array $data, Action $action): void {
                try {
                    $record->void(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (ExpenseRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('Expense voided.'))->send();
            });
    }

    /**
     * "Spent 32,000.00 ETB in 12 expenses", for the expenses the filters find.
     *
     * @param  Builder<Expense>  $query
     */
    private static function totalsLine(Builder $query): string
    {
        $totals = Expense::totalsOf($query);

        return trans_choice('{0} Nothing spent|{1} Spent :amount in 1 expense|[2,*] Spent :amount in :count expenses', $totals['count'], ['amount' => $totals['spent']->format()]);
    }

    /**
     * @return array<int, string>
     */
    private static function categoryOptions(bool $withArchived): array
    {
        $query = ExpenseCategory::query()->orderBy('id');

        if ($withArchived) {
            $query->withTrashed();
        }

        return $query->get()->mapWithKeys(fn (ExpenseCategory $category): array => [(int) $category->getKey() => $category->displayName()])->all();
    }

    /**
     * The branches the staff member works at, and the whole gym for owners and accountants.
     *
     * @return array<int|string, string>
     */
    private static function branchOptions(): array
    {
        $staff = app(CurrentStaff::class)->get();
        $options = [];

        if (in_array($staff->role, Expense::ROLES_FOR_THE_WHOLE_GYM, true)) {
            $options['gym'] = __('The whole gym');
        }

        foreach ($staff->branchesWorkedAt() as $branch) {
            $options[(int) $branch->getKey()] = (string) $branch->name;
        }

        return $options;
    }

    private static function defaultBranch(): int|string|null
    {
        $options = self::branchOptions();

        return count($options) === 1 ? array_key_first($options) : null;
    }

    private static function summaryOf(Get $get): string
    {
        $category = is_numeric($get('expense_category_id')) ? ExpenseCategory::query()->find((int) $get('expense_category_id')) : null;

        try {
            $amount = Money::of((string) $get('amount'));
        } catch (InvalidMoneyAmount) {
            return __('Fill in the category and amount.');
        }

        if ($category === null) {
            return __('Fill in the category and amount.');
        }

        $where = $get('branch') === 'gym' ? __('the whole gym') : (string) Branch::query()->find((int) $get('branch'))?->name;

        return __(':amount on :category for :where.', ['amount' => $amount->format(), 'category' => $category->displayName(), 'where' => $where]);
    }
}
