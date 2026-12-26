<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Reports\Csv;
use App\Reports\ReportPeriod;
use App\Reports\TrainerPayReport;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * What each trainer earned in a month (ADR 0052): their rate, sessions
 * completed and missed, and the money, fixed on each session when it was
 * marked. Owners and managers set the rates; the pay is recorded as a
 * Salaries expense (ADR 0047). Managers see the trainers and training at
 * their branches.
 */
class TrainerPay extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Training;

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'Trainer pay';

    protected ?string $subheading = 'What each trainer earned for the sessions they gave in a month, at their rate when each was marked.';

    /**
     * The month's earnings, worked out once for the page.
     *
     * @var array{key: string, earnings: array<int, array{completed: int, no_shows: int, earned: Money}>}|null
     */
    private ?array $earnings = null;

    /**
     * The trainers' rates, keyed by trainer id, looked up once for the page.
     *
     * @var array<int, TrainerRate>|null
     */
    private ?array $rates = null;

    /**
     * The trainers paid through staff pay in the month, looked up once for
     * the page.
     *
     * @var array{month: string, staff_ids: list<int>}|null
     */
    private ?array $onStaffPay = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', TrainerRate::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedWallet, __('No trainers yet'), __('Add staff with the Trainer role to sell training with them.'))
            ->query(fn (): Builder => $this->trainers())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'branches']))
            ->description(fn (): string => $this->totalLine())
            ->columns([
                TextColumn::make('user.name')->label(__('Trainer'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Staff $record): string => $record->works_at_all_branches ? __('Every branch') : $record->branches->sortBy('name')->pluck('name')->implode(', ')),
                TextColumn::make('rate')->label(__('Pay a session'))
                    ->state(fn (Staff $record): string => $this->rateOf($record))
                    ->badge()
                    ->color(fn (Staff $record): string => $this->rateRecordOf($record) === null ? 'warning' : 'gray'),
                TextColumn::make('completed')->label(__('Completed'))
                    ->state(fn (Staff $record): int => $this->earningsOf($record)['completed'])
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('no_shows')->label(__('No-shows'))
                    ->state(fn (Staff $record): int => $this->earningsOf($record)['no_shows'])
                    ->numeric()
                    ->alignEnd(),
                Tables::money('earned', fn (Staff $record): Money => $this->earningsOf($record)['earned'], __('Earned'))
                    ->weight(FontWeight::Bold)
                    ->color('success'),
            ])
            ->filters([
                SelectFilter::make('month')->label(__('Month'))
                    ->native(false)
                    ->options(fn (): array => self::monthOptions())
                    ->default(self::today()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => self::theirBranches()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $query) => $query->where('works_at_all_branches', true)->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey((int) $data['value'])))
                        : $query),
            ])
            ->recordActions([
                $this->setRateAction(),
                $this->recordPayoutAction(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')->label(__('Download CSV'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('export', TrainerRate::class))
                ->action(fn (): StreamedResponse => Csv::download(new TrainerPayReport($this->period()))),
        ];
    }

    private function setRateAction(): Action
    {
        return Action::make('setRate')->label(__('Set pay'))
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->modalDescription(fn (Staff $record): string => __('What :name earns for each session they give. A new rate counts for sessions marked from now on.', ['name' => (string) $record->user?->name]))
            ->visible(fn (): bool => Gate::allows('create', TrainerRate::class))
            ->fillForm(fn (Staff $record): array => [
                'kind' => $this->rateRecordOf($record)->kind->value ?? TrainerRateKind::Percent->value,
                'percent' => $this->rateRecordOf($record)?->percent,
                'amount' => $this->rateRecordOf($record)?->kind === TrainerRateKind::PerSession ? $this->rateRecordOf($record)->amount()->toDecimal() : null,
            ])
            ->schema([
                Select::make('kind')->label(__('Paid'))
                    ->required()
                    ->native(false)
                    ->options([
                        TrainerRateKind::Percent->value => __('A share of each session\'s price'),
                        TrainerRateKind::PerSession->value => __('A fixed amount a session'),
                    ])
                    ->live(),
                TextInput::make('percent')->label(__('Share'))
                    ->integer()
                    ->minValue(0)
                    ->maxValue(100)
                    ->suffix('%')
                    ->placeholder('40')
                    ->helperText(__('Of the training\'s price shared over its sessions: 40% of a 6,000 ETB, 10-session package is 240 ETB a session.'))
                    ->visible(fn (Get $get): bool => $get('kind') === TrainerRateKind::Percent->value)
                    ->required(fn (Get $get): bool => $get('kind') === TrainerRateKind::Percent->value),
                TextInput::make('amount')->label(__('Amount'))
                    ->prefix('ETB')
                    ->placeholder('250')
                    ->visible(fn (Get $get): bool => $get('kind') === TrainerRateKind::PerSession->value)
                    ->required(fn (Get $get): bool => $get('kind') === TrainerRateKind::PerSession->value)
                    ->rules(fn (): array => [new ValidMoneyAmount]),
            ])
            ->action(function (array $data, Staff $record): void {
                $kind = TrainerRateKind::from((string) $data['kind']);
                TrainerRate::setFor($record, $kind, $kind === TrainerRateKind::Percent ? (int) $data['percent'] : Money::of((string) $data['amount']), app(CurrentStaff::class)->get());
                $this->rates = null;

                Notification::make()->success()->title(__('Pay set for :name.', ['name' => (string) $record->user?->name]))->send();
            });
    }

    private function recordPayoutAction(): Action
    {
        return Action::make('recordPayout')->label(__('Record pay'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalDescription(fn (Staff $record): string => __(':name earned :earned in :month. Recording it adds an expense, so profit counts it.', [
                'name' => (string) $record->user?->name,
                'earned' => $this->earningsOf($record)['earned']->format(),
                'month' => Dates::month($this->monthStart()),
            ]))
            // From the month their staff pay starts, their sessions are paid with it (ADR 0080).
            ->visible(fn (Staff $record): bool => Gate::allows('create', Expense::class) && ! $this->isOnStaffPay($record))
            ->fillForm(fn (Staff $record): array => [
                'amount' => $this->earningsOf($record)['earned']->toDecimal(),
                'expense_category_id' => ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Salaries)->value('id'),
                'paid_on' => self::today()->toDateString(),
            ])
            ->schema([
                TextInput::make('amount')->label(__('Amount'))->required()->prefix('ETB')->rules(fn (): array => [new ValidMoneyAmount]),
                Grid::make(2)->schema([
                    Select::make('method')->label(__('Method'))
                        ->required()
                        ->native(false)
                        ->options(collect(PaymentMethod::forTheDesk())->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => __($method->label())])->all()),
                    DatePicker::make('paid_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Paid on'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->maxDate(self::today()->toDateString()),
                ]),
                Grid::make(2)->schema([
                    Select::make('expense_category_id')->label(__('Category'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => ExpenseCategory::query()->orderBy('id')->get()->mapWithKeys(fn (ExpenseCategory $category): array => [(int) $category->getKey() => $category->displayName()])->all()),
                    Select::make('branch_id')->label(__('Branch'))
                        ->native(false)
                        ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->placeholder(__('The whole gym'))
                        ->required(fn (): bool => ! in_array(app(CurrentStaff::class)->get()->role, Expense::ROLES_FOR_THE_WHOLE_GYM, true)),
                ]),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                $month = Dates::month($this->monthStart());

                try {
                    Expense::record(
                        app(CurrentStaff::class)->get(),
                        ExpenseCategory::query()->findOrFail((int) $data['expense_category_id']),
                        Money::of((string) $data['amount']),
                        CarbonImmutable::parse((string) $data['paid_on']),
                        PaymentMethod::from((string) $data['method']),
                        filled($data['branch_id'] ?? null) ? Branch::query()->findOrFail((int) $data['branch_id']) : null,
                        payee: (string) $record->user?->name,
                        note: __('Training pay for :month', ['month' => $month]),
                    );
                } catch (ExpenseRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Pay recorded as an expense.'))->send();
            });
    }

    /**
     * Whether the trainer is paid through staff pay in the month shown, so
     * paying their sessions here would pay them twice.
     */
    private function isOnStaffPay(Staff $trainer): bool
    {
        $month = $this->monthStart();

        if ($this->onStaffPay === null || $this->onStaffPay['month'] !== $month->toDateString()) {
            $this->onStaffPay = ['month' => $month->toDateString(), 'staff_ids' => array_keys(PayTerms::inMonth($month))];
        }

        return in_array($trainer->id, $this->onStaffPay['staff_ids'], true);
    }

    /**
     * The trainers the staff member may see: at their branches.
     *
     * @return Builder<Staff>
     */
    private function trainers(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return Staff::query()
            ->where('role', StaffRole::Trainer)
            ->when($branchIds !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('works_at_all_branches', true)
                ->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey($branchIds))));
    }

    /**
     * @return array{completed: int, no_shows: int, earned: Money}
     */
    private function earningsOf(Staff $trainer): array
    {
        $period = $this->period();
        $key = $period->from->toDateString().'|'.implode(',', $period->branchIds ?? []);

        if ($this->earnings === null || $this->earnings['key'] !== $key) {
            $this->earnings = ['key' => $key, 'earnings' => TrainingSession::earningsBetween($period->startsAt(), $period->endsBefore(), $period->branchIds)];
        }

        return $this->earnings['earnings'][$trainer->id] ?? ['completed' => 0, 'no_shows' => 0, 'earned' => Money::zero()];
    }

    /**
     * "Earned 4,800.00 ETB for 20 sessions in November 2026."
     */
    private function totalLine(): string
    {
        $earned = Money::zero();
        $sessions = 0;

        foreach ($this->trainers()->get() as $trainer) {
            $earnings = $this->earningsOf($trainer);
            $earned = $earned->add($earnings['earned']);
            $sessions += $earnings['completed'] + $earnings['no_shows'];
        }

        return trans_choice('{0} No sessions marked in :month.|{1} Earned :amount for 1 session in :month.|[2,*] Earned :amount for :count sessions in :month.', $sessions, [
            'amount' => $earned->format(),
            'month' => Dates::month($this->monthStart()),
        ]);
    }

    /**
     * The month chosen, for the staff member's branches (or the one chosen).
     */
    private function period(): ReportPeriod
    {
        $staff = app(CurrentStaff::class)->get();
        $branch = $this->tableFilters['branch']['value'] ?? null;
        $start = $this->monthStart();

        return new ReportPeriod(
            app(CurrentOrganization::class)->get(),
            $start,
            $start->endOfMonth()->startOfDay(),
            filled($branch) ? [(int) $branch] : $staff->limitedToBranchIds(),
        );
    }

    private function monthStart(): CarbonImmutable
    {
        $month = $this->tableFilters['month']['value'] ?? null;

        return is_string($month) && preg_match('/^\d{4}-\d{2}$/', $month) === 1
            ? CarbonImmutable::parse("{$month}-01")
            : self::today()->startOfMonth();
    }

    /**
     * This month and the eleven before it, newest first.
     *
     * @return array<string, string>
     */
    private static function monthOptions(): array
    {
        $options = [];
        $month = self::today()->startOfMonth();

        for ($i = 0; $i < 12; $i++) {
            $options[$month->format('Y-m')] = Dates::month($month);
            $month = $month->subMonth();
        }

        return $options;
    }

    private function rateRecordOf(Staff $trainer): ?TrainerRate
    {
        $this->rates ??= TrainerRate::query()->get()->keyBy('trainer_staff_id')->all();

        return $this->rates[$trainer->id] ?? null;
    }

    private function rateOf(Staff $trainer): string
    {
        $rate = $this->rateRecordOf($trainer);

        return match (true) {
            $rate === null => __('Not set'),
            $rate->kind === TrainerRateKind::Percent => __(':percent% of the price', ['percent' => (int) $rate->percent]),
            default => $rate->amount()->format(),
        };
    }

    /**
     * @return Builder<Branch>
     */
    private static function theirBranches(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? Branch::query() : Branch::query()->whereKey($branchIds);
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
