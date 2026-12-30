<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\AuthorityPayment;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\ApprovePayAction;
use App\Filament\Staff\Actions\MakeBankFilesAction;
use App\Filament\Staff\Actions\MarkPaidAction;
use App\Filament\Staff\Actions\PaidHowFields;
use App\Filament\Staff\Actions\PaySettingsAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Actions\SetPayAction;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\RepeatingExpenses\RepeatingExpenseResource;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\MonthOfPay;
use App\Filament\Staff\Support\Months;
use App\Filament\Staff\Support\PayText;
use App\Filament\Staff\Support\PayWarnings;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Reports\Csv;
use App\Reports\StaffPayReport;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * What everyone is paid for a month (ADR 0080): what they earned, what is
 * taken off and what is still to look at. Owners and accountants prepare it;
 * owners approve it, one person or several at a time.
 */
class StaffPay extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    /**
     * From the address, so a link can open it filtered.
     *
     * @var array<string, mixed>|null
     */
    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    /** The status filter's value for people whose pay isn't set. */
    private const NOT_SET = 'not_set';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Staff pay';

    protected static ?string $slug = 'staff-pay';

    protected ?string $subheading = 'What each person earned in a month, from their salary, hours and sessions. Look at what is suggested, then an owner approves it.';

    private ?MonthOfPay $shown = null;

    /**
     * What the month owes the tax office and the pension fund, looked up once
     * for the page.
     *
     * @var array{month: string, income_tax: array{owed: Money, left: Money}, pension: array{owed: Money, left: Money}}|null
     */
    private ?array $owed = null;

    public static function canAccess(): bool
    {
        return Gate::allows('seePay', MonthPay::class);
    }

    /**
     * @return array<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), StaffPayMonth::getRouteName(), PayAccounts::getRouteName(), BankFiles::getRouteName()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make(__('Salaries are also a repeating expense'))
                ->description(__('It records them by itself each month, so they would count twice. Stop it once you pay staff here.'))
                ->warning()
                ->visible(fn (): bool => SalariesElsewhere::repeatingIn($this->month()) > 0)
                ->footer([
                    Action::make('repeatingExpenses')->label(__('Repeating expenses'))
                        ->link()
                        ->url(RepeatingExpenseResource::getUrl()),
                ]),
            Section::make(fn (): string => Dates::month($this->month()))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    Grid::make(['default' => 2, 'lg' => 5])->schema([
                        TextEntry::make('people')->label(__('People'))
                            ->state(fn (): int => $this->shown()->people->count()),
                        TextEntry::make('earned')->label(__('Earned'))
                            ->state(fn (): string => $this->shown()->total(fn (PaySheet $sheet): Money => $sheet->earned())->format()),
                        TextEntry::make('taken_off')->label(__('Deductions'))
                            ->state(fn (): string => $this->shown()->total(fn (PaySheet $sheet): Money => $sheet->takenOff())->format()),
                        TextEntry::make('net')->label(__('To pay'))
                            ->state(fn (): string => $this->shown()->total(fn (PaySheet $sheet): Money => $sheet->net())->format())
                            ->weight(FontWeight::Bold),
                        TextEntry::make('approved')->label(__('Approved'))
                            ->state(fn (): string => __(':count of :all', ['count' => $this->countOf(MonthPayStatus::Approved, MonthPayStatus::Paid), 'all' => $this->shown()->people->count()]))
                            ->helperText(fn (): ?string => $this->countOf(MonthPayStatus::Paid) === 0 ? null : trans_choice('{1} 1 paid|[2,*] :count paid', $this->countOf(MonthPayStatus::Paid))),
                    ]),
                ]),
            $this->authoritiesSection(),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')->label(__('Download CSV'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->action(fn (): StreamedResponse => Csv::download(new StaffPayReport(app(CurrentOrganization::class)->get(), $this->month(), app(CurrentStaff::class)->get()))),
            MakeBankFilesAction::make()
                ->inMonth(fn (): CarbonImmutable => $this->month())
                ->visible(fn (): bool => $this->countOf(MonthPayStatus::Approved) > 0 && Gate::allows('makeBankFile', BankFile::class)),
            Action::make('bankFiles')->label(__('Bank files'))
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn (): bool => BankFiles::exist())
                ->url(fn (): string => BankFiles::getUrl()),
            Action::make('accounts')->label(__('Bank accounts'))
                ->icon(Heroicon::OutlinedBuildingLibrary)
                ->color('gray')
                ->badge(fn (): ?int => PayAccounts::waiting() ?: null)
                ->badgeColor('warning')
                ->url(fn (): string => PayAccounts::getUrl()),
            PaySettingsAction::make()->after(fn () => $this->forget()),
        ];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedWallet, __('Nobody to show'), __('Staff show here with what they are paid for the month.'))
            ->query(fn (): Builder => Staff::query()->withTrashed()->whereKey([...$this->shown()->people->modelKeys(), ...$this->shown()->withoutPay->modelKeys()]))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user')->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id')))
            ->recordUrl(fn (Staff $record): ?string => $this->sheetOf($record) === null ? null : StaffPayMonth::of($record, $this->month()))
            ->checkIfRecordIsSelectableUsing(fn (Staff $record): bool => $this->isToApprove($record) || $this->isToPay($record))
            ->columns([
                TextColumn::make('user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Staff $record): string => $record->trashed() ? __('Archived') : Badges::label($record->role)),
                TextColumn::make('pay')->label(__('Pay'))
                    ->state(fn (Staff $record): string => $this->payOf($record))
                    ->color(fn (Staff $record): string => $this->sheetOf($record) === null ? 'warning' : 'gray'),
                Tables::money('earned', fn (Staff $record): ?Money => $this->sheetOf($record)?->earned(), __('Earned'))->placeholder('–'),
                Tables::money('taken_off', fn (Staff $record): ?Money => $this->sheetOf($record)?->takenOff(), __('Deductions'))->placeholder('–'),
                Tables::money('net', fn (Staff $record): ?Money => $this->sheetOf($record)?->net(), __('To pay'))->placeholder('–')
                    ->weight(FontWeight::Bold),
                TextColumn::make('look_at')->label(__('To look at'))
                    ->state(fn (Staff $record): array => $this->toLookAt($record))
                    ->badge()
                    ->color('warning')
                    ->listWithLineBreaks()
                    ->placeholder('–'),
                Tables::badge('status', __('Status'))
                    ->state(fn (Staff $record): ?MonthPayStatus => $this->sheetOf($record)?->status)
                    ->description(fn (Staff $record): ?string => $this->isInABankFile($record) ? __('In a bank file') : null)
                    ->placeholder('–'),
            ])
            ->filters([
                SelectFilter::make('month')->label(__('Month'))
                    ->native(false)
                    ->options(fn (): array => Months::options(self::today()))
                    ->default(self::today()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options([...Badges::options(MonthPayStatus::class), self::NOT_SET => __('Pay not set')])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereKey($this->idsWith((string) $data['value'])) : $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): void {
                        /** @var Builder<Staff> $query */
                        $query->atAnyOfBranches(filled($data['value'] ?? null) ? [(int) $data['value']] : null);
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ApprovePayAction::make()
                        ->inMonth(fn (): CarbonImmutable => $this->month())
                        ->visible(fn (Staff $record): bool => $this->isToApprove($record))
                        ->after(fn () => $this->forget()),
                    MarkPaidAction::make()
                        ->inMonth(fn (): CarbonImmutable => $this->month())
                        ->visible(fn (Staff $record): bool => $this->isToPay($record))
                        ->after(fn () => $this->forget()),
                    SetPayAction::make()
                        ->inMonth(fn (): CarbonImmutable => $this->month())
                        ->after(fn () => $this->forget()),
                ]),
            ])
            ->toolbarActions([
                $this->approveSelectedAction(),
                $this->markSelectedPaidAction(),
            ]);
    }

    /**
     * The income tax and pension the month's approved pay owes, and recording
     * each as paid over. For those who see everyone's pay.
     */
    private function authoritiesSection(): Section
    {
        $entry = fn (StaffPayExpense $kind, string $label): TextEntry => TextEntry::make($kind->value)->label($label)
            ->visible(fn (): bool => $this->owedFor($kind)['owed']->isPositive())
            ->state(fn (): string => $this->owedFor($kind)['owed']->format())
            ->weight(FontWeight::Bold)
            ->helperText(fn (): string => $this->owedFor($kind)['left']->isZero() ? __('Paid over') : __('Still to pay over: :left', ['left' => $this->owedFor($kind)['left']->format()]));

        return Section::make(__('Income tax and pension'))
            ->key('authorities')
            ->description(__('What the approved pay owes the tax office and the pension fund, the gym\'s part included.'))
            ->icon(Heroicon::OutlinedBuildingLibrary)
            ->visible(fn (): bool => Gate::allows('payAuthorities', MonthPay::class) && ($this->owedFor(StaffPayExpense::IncomeTax)['owed']->isPositive() || $this->owedFor(StaffPayExpense::Pension)['owed']->isPositive()))
            ->headerActions([
                $this->payOverAction(StaffPayExpense::IncomeTax, __('Record tax as paid')),
                $this->payOverAction(StaffPayExpense::Pension, __('Record pension as paid')),
                $this->undoPayOverAction(),
            ])
            ->schema([
                Grid::make(2)->schema([$entry(StaffPayExpense::IncomeTax, __('Income tax')), $entry(StaffPayExpense::Pension, __('Pension'))]),
            ]);
    }

    /**
     * What the month owes of the income tax or the pension, and what of it is
     * left to pay over.
     *
     * @return array{owed: Money, left: Money}
     */
    private function owedFor(StaffPayExpense $kind): array
    {
        $month = $this->month()->toDateString();

        if ($this->owed === null || $this->owed['month'] !== $month) {
            $this->owed = ['month' => $month, ...AuthorityPayment::standingsOf($this->month())];
        }

        return $this->owed[$kind === StaffPayExpense::Pension ? 'pension' : 'income_tax'];
    }

    private function payOverAction(StaffPayExpense $kind, string $label): Action
    {
        return Action::make("pay_{$kind->value}")->label($label)
            ->icon(Heroicon::OutlinedBuildingLibrary)
            ->modalIcon(Heroicon::OutlinedBuildingLibrary)
            ->modalWidth(Width::Large)
            ->modalDescription(fn (): string => __(':amount for :month. It is recorded as a Taxes expense of the whole gym.', ['amount' => $this->owedFor($kind)['left']->format(), 'month' => Dates::month($this->month())]))
            ->visible(fn (): bool => $this->owedFor($kind)['left']->isPositive() && Gate::allows('payAuthorities', MonthPay::class))
            ->schema(fn (): array => PaidHowFields::fields())
            ->action(function (array $data, Action $action) use ($kind): void {
                try {
                    AuthorityPayment::record(app(CurrentOrganization::class)->get(), $kind, $this->month(), PaidHowFields::read($data), app(CurrentStaff::class)->get());
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->forget();
                Notification::make()->success()->title(__('Recorded as paid over.'))->send();
            });
    }

    private function undoPayOverAction(): Action
    {
        $payments = fn (): array => AuthorityPayment::query()->with('expense')->where('month', $this->month()->toDateString())->whereNull('undone_at')->orderBy('id')->get()
            ->mapWithKeys(fn (AuthorityPayment $payment): array => [$payment->id => __(':what: :amount, :date', ['what' => __($payment->kind->label()), 'amount' => $payment->amount->format(), 'date' => Dates::short($payment->expense->paid_on)])])->all();

        return Action::make('undoPayOver')->label(__('Undo'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::Medium)
            ->modalHeading(__('Undo tax or pension recorded by mistake'))
            ->modalDescription(__('Its expense is voided too.'))
            ->visible(fn (): bool => Gate::allows('approvePay', MonthPay::class) && $payments() !== [])
            ->schema(fn (): array => [
                Select::make('payment_id')->label(__('What to undo'))->required()->native(false)->options($payments()),
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(200)->rows(2)->placeholder(__('Wrong month')),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    AuthorityPayment::query()->findOrFail((int) $data['payment_id'])->undo(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->forget();
                Notification::make()->success()->title(__('Undone.'))->send();
            });
    }

    private function markSelectedPaidAction(): BulkAction
    {
        return BulkAction::make('markSelectedPaid')->label(__('Mark paid'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalWidth(Width::Large)
            ->modalHeading(__('Mark several people paid'))
            ->modalDescription(fn (Collection $records): string => implode(' ', [
                trans_choice('{1} 1 person, :net to pay.|[2,*] :count people, :net to pay.', $records->count(), ['net' => $this->netOf(self::peopleIn($records))->format()]),
                __('Each is recorded as a Salaries expense of the whole gym, without a name.'),
            ]))
            ->deselectRecordsAfterCompletion()
            ->schema(fn (): array => PaidHowFields::fields())
            ->action(function (array $data, Collection $records, BulkAction $action): void {
                try {
                    $how = PaidHowFields::read($data);
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $pays = MonthPay::query()->where('month', $this->month()->toDateString())->get()->keyBy('staff_id');
                $this->doForEach(self::peopleIn($records), function (Staff $person) use ($pays, $how): void {
                    abort_unless(Gate::allows('payPerson', [MonthPay::class, $person]), 403);
                    ($pays->get($person->id) ?? throw PayRefused::notApprovedYet())->markPaid($how, app(CurrentStaff::class)->get());
                }, '{0} Nobody was marked paid.|{1} 1 person marked paid.|[2,*] :count people marked paid.');
            });
    }

    private function approveSelectedAction(): BulkAction
    {
        return BulkAction::make('approveSelected')->label(__('Approve'))
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->modalIcon(Heroicon::OutlinedCheckBadge)
            ->modalHeading(__('Approve several people\'s pay'))
            ->modalDescription(fn (Collection $records): string => implode(' ', array_filter([
                trans_choice('{1} 1 person, :net to pay.|[2,*] :count people, :net to pay.', $records->count(), ['net' => $this->netOf(self::peopleIn($records))->format()]),
                ApprovePayAction::whatApprovingDoes($this->month()),
            ])))
            ->visible(fn (): bool => Gate::allows('approvePay', MonthPay::class))
            ->deselectRecordsAfterCompletion()
            ->fillForm(fn (Collection $records): array => ['seen' => self::peopleIn($records)->mapWithKeys(fn (Staff $person): array => [$person->id => $this->sheetOf($person)?->net()->minor])->all()])
            ->schema(fn (Collection $records): array => [
                Hidden::make('seen'),
                ...$this->calloutFor(self::peopleIn($records)),
            ])
            ->action(function (array $data, Collection $records): void {
                $this->doForEach(
                    self::peopleIn($records),
                    fn (Staff $person): MonthPay => MonthPay::approve($person, $this->month(), Money::ofMinor((int) ($data['seen'][$person->id] ?? 0)), false, app(CurrentStaff::class)->get()),
                    '{0} Nobody\'s pay was approved.|{1} 1 person\'s pay approved.|[2,*] :count people\'s pay approved.',
                );
            });
    }

    /**
     * Do it for each person ticked, and say for how many and why not for the
     * others.
     *
     * @param  BaseCollection<int, Staff>  $people
     * @param  Closure(Staff): mixed  $change
     * @param  string  $done  a trans_choice text
     */
    private function doForEach(BaseCollection $people, Closure $change, string $done): void
    {
        $refused = [];

        foreach ($people as $person) {
            try {
                $change($person);
            } catch (PayRefused $refusal) {
                $refused[] = $person->user?->name.': '.$refusal->getMessage();
            }
        }

        $this->forget();

        Notification::make()
            ->status($refused === [] ? 'success' : 'warning')
            ->title(trans_choice($done, $people->count() - count($refused)))
            ->body($refused === [] ? null : e(implode(' ', $refused)))
            ->send();
    }

    /**
     * The people ticked.
     *
     * @param  Collection<int, Model>  $records
     * @return BaseCollection<int, Staff>
     */
    private static function peopleIn(Collection $records): BaseCollection
    {
        return $records->toBase()->filter(fn (Model $record): bool => $record instanceof Staff)->values();
    }

    /**
     * Whose pay still has something to look at, before it is approved with
     * the others'.
     *
     * @param  BaseCollection<int, Staff>  $people
     * @return list<Callout>
     */
    private function calloutFor(BaseCollection $people): array
    {
        $names = $people->filter(fn (Staff $person): bool => $this->toLookAt($person) !== [])
            ->map(fn (Staff $person): string => $person->user?->name.' ('.implode(', ', $this->toLookAt($person)).')');

        return $names->isEmpty() ? [] : [Callout::make(__('Still to look at'))->description($names->implode(', '))->warning()];
    }

    /**
     * @param  BaseCollection<int, Staff>  $people
     */
    private function netOf(BaseCollection $people): Money
    {
        return $people->reduce(fn (Money $sum, Staff $person): Money => $sum->add($this->sheetOf($person)?->net() ?? Money::zero()), Money::zero());
    }

    private function isToApprove(Staff $person): bool
    {
        $status = $this->sheetOf($person)?->status;

        return ($status === MonthPayStatus::Preparing || $status === MonthPayStatus::Waiting) && Gate::allows('approvePay', MonthPay::class);
    }

    /**
     * Whether their pay is paid with a bank file, not on its own (ADR 0086).
     */
    private function isInABankFile(Staff $person): bool
    {
        return in_array($person->id, $this->shown()->inBankFiles, true);
    }

    private function isToPay(Staff $person): bool
    {
        return $this->sheetOf($person)?->status === MonthPayStatus::Approved && ! $this->isInABankFile($person) && Gate::allows('payPerson', [MonthPay::class, $person]);
    }

    private function payOf(Staff $person): string
    {
        $sheet = $this->sheetOf($person);

        return $sheet === null ? __('Not set') : PayText::terms($sheet->basis, $sheet->rate);
    }

    /**
     * @return list<string>
     */
    private function toLookAt(Staff $person): array
    {
        $sheet = $this->sheetOf($person);

        return $sheet === null || $sheet->status === MonthPayStatus::Approved || $sheet->status === MonthPayStatus::Paid
            ? []
            : PayWarnings::inShort($sheet, $this->shown()->paidElsewhere[$person->id] ?? null);
    }

    /**
     * The people whose pay stands so.
     *
     * @return list<int>
     */
    private function idsWith(string $status): array
    {
        if ($status === self::NOT_SET) {
            return array_values(array_map(intval(...), $this->shown()->withoutPay->modelKeys()));
        }

        return array_keys(array_filter($this->shown()->sheets, fn (PaySheet $sheet): bool => $sheet->status->value === $status));
    }

    private function countOf(MonthPayStatus ...$statuses): int
    {
        return count(array_filter($this->shown()->sheets, fn (PaySheet $sheet): bool => in_array($sheet->status, $statuses, true)));
    }

    private function sheetOf(Staff $person): ?PaySheet
    {
        return $this->shown()->sheets[$person->id] ?? null;
    }

    private function shown(): MonthOfPay
    {
        $month = $this->month();

        return $this->shown = $this->shown?->month->equalTo($month) === true ? $this->shown : MonthOfPay::of($month);
    }

    /**
     * Look the month up again, once something in it changed.
     */
    private function forget(): void
    {
        $this->shown = null;
        $this->owed = null;
    }

    private function month(): CarbonImmutable
    {
        return Months::chosen($this->tableFilters['month']['value'] ?? null, self::today());
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}
