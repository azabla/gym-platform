<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\BankFileLine;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\MonthPayLine;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Payroll\Sheets\SheetLine;
use App\Domains\Payroll\Sheets\Suggestion;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\ApprovePayAction;
use App\Filament\Staff\Actions\GiveAdvanceAction;
use App\Filament\Staff\Actions\MarkPaidAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Actions\SetPayAction;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Months;
use App\Filament\Staff\Support\PayText;
use App\Filament\Staff\Support\PayWarnings;
use App\Filament\Staff\Support\RepeatingAmountsSection;
use App\Filament\Staff\Support\ShiftTexts;
use App\Filament\Staff\Support\Tables;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;

/**
 * One person's pay for a month (ADR 0080): each amount and what it comes
 * from, the suggestions to accept, change or leave out, and amounts typed by
 * hand. Once approved it only shows what was fixed.
 */
class StaffPayMonth extends Page implements HasTable
{
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'staff-pay/person';

    #[Url]
    public ?int $person = null;

    #[Url]
    public ?string $month = null;

    private ?Staff $staff = null;

    /** Worked out once a request, and again after something changed. */
    private ?PaySheet $sheet = null;

    public static function canAccess(): bool
    {
        return Gate::allows('seePay', MonthPay::class);
    }

    /**
     * The address of the person's month.
     */
    public static function of(Staff $person, CarbonImmutable $month): string
    {
        return self::getUrl(['person' => $person->id, 'month' => $month->format('Y-m')]);
    }

    public function mount(): void
    {
        if ($this->sheetOrNull() === null) {
            $this->redirect($this->everyone());
        }
    }

    public function getTitle(): string
    {
        return __(':name\'s pay, :month', ['name' => (string) $this->staff()?->user?->name, 'month' => Dates::month($this->monthShown())]);
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [$this->everyone() => __('Staff pay'), Dates::month($this->monthShown())];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components(fn (): array => [
            ...array_map(fn (string $warning): Callout => Callout::make($warning)->warning(), $this->warnings()),
            Callout::make(__('In a bank file'))
                ->description(__('Mark the file paid once the bank sent it, or cancel it to pay another way or send this back.'))
                ->info()
                ->visible(fn (): bool => $this->isInABankFile())
                ->footer([
                    Action::make('bankFiles')->label(__('Bank files'))->link()->url(fn (): string => BankFiles::getUrl()),
                ]),
            Section::make(__('At a glance'))
                ->icon(Heroicon::OutlinedSparkles)
                ->schema([
                    Grid::make(['default' => 2, 'lg' => 5])->schema([
                        TextEntry::make('status')->label(__('Status'))
                            ->badge()
                            ->state(fn (): MonthPayStatus => $this->sheet()->status)
                            ->formatStateUsing(fn (MonthPayStatus $state): string => Badges::label($state))
                            ->color(fn (MonthPayStatus $state): string => Badges::color($state))
                            ->icon(fn (MonthPayStatus $state): ?Heroicon => Badges::icon($state))
                            ->helperText(fn (): ?string => $this->whoAndWhen()),
                        TextEntry::make('pay')->label(__('Pay'))
                            ->state(fn (): string => PayText::terms($this->sheet()->basis, $this->sheet()->rate)),
                        TextEntry::make('earned')->label(__('Earned'))
                            ->state(fn (): string => $this->sheet()->earned()->format()),
                        TextEntry::make('taken_off')->label(__('Deductions'))
                            ->state(fn (): string => $this->sheet()->takenOff()->format()),
                        TextEntry::make('net')->label(fn (): string => $this->sheet()->status === MonthPayStatus::Paid ? __('Paid') : __('To pay'))
                            ->state(fn (): string => $this->sheet()->net()->format())
                            ->weight(FontWeight::Bold)
                            ->helperText(fn (): ?string => $this->gymsPension()),
                    ]),
                ]),
            EmbeddedTable::make(),
            RepeatingAmountsSection::make(fn (): Staff => $this->staffOrFail(), fn (): CarbonImmutable => $this->monthShown(), fn () => $this->forget()),
            $this->advancesSection(),
            Section::make(__('What they worked'))
                ->description(__('From their clock-ins against the rota, on the days they are paid for.'))
                ->icon(Heroicon::OutlinedClock)
                ->headerActions([
                    Action::make('hours')->label(__('Hours worked'))
                        ->link()
                        ->visible(fn (): bool => Hours::canAccess())
                        ->url(fn (): string => Hours::getUrl(['filters' => ['month' => ['value' => $this->monthShown()->format('Y-m')]]])),
                ])
                ->schema([
                    Grid::make(['default' => 2, 'lg' => 6])->schema([
                        $this->fact('on_the_rota', __('On the rota'), fn (): string => ShiftTexts::duration($this->sheet()->facts->hours->rotaMinutes)),
                        $this->fact('worked', __('Worked'), fn (): string => ShiftTexts::duration($this->sheet()->facts->hours->workedMinutes)),
                        $this->fact('extra', __('Extra'), fn (): string => ShiftTexts::duration($this->sheet()->facts->hours->extraMinutes)),
                        $this->fact('missed', __('Shifts missed'), fn (): string => (string) $this->sheet()->facts->hours->missedShifts),
                        $this->fact('late', __('Late or gone early'), fn (): string => (string) $this->sheet()->facts->hours->timesLateOrEarly),
                        $this->fact('sessions', __('Training sessions'), fn (): string => (string) $this->sheet()->facts->sessions),
                    ]),
                ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedWallet, __('Nothing this month'), __('What they earn for the month shows here.'))
            ->records(fn (): array => $this->rows())
            ->paginated(false)
            ->heading(__('What it comes to'))
            ->columns([
                TextColumn::make('what')->label(__('What it is for'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (array $record): ?string => $record['from'])
                    ->wrap(),
                TextColumn::make('note')->label(__('Note'))->placeholder('–')->wrap(),
                TextColumn::make('state')->label(__('How it counts'))
                    ->badge()
                    ->color(fn (array $record): string => $record['color'])
                    ->visible(fn (): bool => $this->isOpen()),
                Tables::money('suggested', fn (array $record): ?Money => $record['suggested'], __('Suggested'))
                    ->placeholder('–')
                    ->visible(fn (): bool => $this->isOpen()),
                Tables::money('amount', fn (array $record): ?Money => $record['amount'], __('Counts'))
                    ->placeholder('–')
                    ->weight(FontWeight::Bold)
                    ->color(fn (array $record): ?string => $record['amount']?->isNegative() === true ? 'danger' : null),
            ])
            ->recordActions([
                Action::make('accept')->label(__('Count it'))
                    ->icon(Heroicon::OutlinedCheck)
                    ->color('success')
                    ->visible(fn (array $record): bool => $record['isToDecide'] && $this->mayPrepare())
                    ->action(fn (array $record, Action $action) => $this->decide($record, self::sizeOf($record['suggested']), null, $action)),
                Action::make('leaveOut')->label(__('Leave out'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('gray')
                    ->visible(fn (array $record): bool => $record['isSuggested'] && ! $record['isLeftOut'] && $this->mayPrepare())
                    ->action(fn (array $record, Action $action) => $this->decide($record, Money::zero(), null, $action)),
                $this->leaveOutRepeatingAction(),
                $this->putBackRepeatingAction(),
                $this->changeAction(),
                Action::make('remove')->label(__('Remove'))
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (array $record): bool => $record['lineId'] !== null && $this->mayPrepare())
                    ->action(function (array $record, Action $action): void {
                        $this->try($action, fn () => MonthPay::removeLine(MonthPayLine::query()->where('month_pay_id', $this->sheet()->id)->findOrFail($record['lineId'])));
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            ApprovePayAction::make()
                ->record(fn (): ?Staff => $this->staff())
                ->inMonth(fn (): CarbonImmutable => $this->monthShown())
                ->visible(fn (): bool => $this->isOpen() && Gate::allows('approvePay', MonthPay::class))
                ->after(fn () => $this->forget()),
            Action::make('send')->label(__('Send for approval'))
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->modalIcon(Heroicon::OutlinedPaperAirplane)
                ->requiresConfirmation()
                ->modalDescription(__('Owners see it is ready. You can still change it until they approve it.'))
                ->visible(fn (): bool => $this->sheetOrNull()?->status === MonthPayStatus::Preparing && $this->mayPrepare() && ! Gate::allows('approvePay', MonthPay::class))
                ->action(fn (Action $action) => $this->try($action, fn () => MonthPay::send($this->staffOrFail(), $this->monthShown(), app(CurrentStaff::class)->get()), __('Sent to the owners.'))),
            Action::make('acceptAll')->label(__('Count all suggestions'))
                ->icon(Heroicon::OutlinedCheck)
                ->color('gray')
                ->modalIcon(Heroicon::OutlinedCheck)
                ->requiresConfirmation()
                ->modalDescription(fn (): string => trans_choice('{0} Nothing is left to decide.|{1} 1 suggestion counts as it is.|[2,*] :count suggestions count as they are.', count($this->sheet()->undecided())))
                ->visible(fn (): bool => $this->mayPrepare() && $this->sheet()->undecided() !== [])
                ->action(fn (Action $action) => $this->try($action, fn () => MonthPay::acceptAll($this->staffOrFail(), $this->monthShown(), app(CurrentStaff::class)->get()))),
            $this->addAmountAction(),
            MarkPaidAction::make()
                ->record(fn (): ?Staff => $this->staff())
                ->inMonth(fn (): CarbonImmutable => $this->monthShown())
                ->visible(fn (): bool => $this->sheetOrNull()?->status === MonthPayStatus::Approved && ! $this->isInABankFile() && Gate::allows('payPerson', [MonthPay::class, $this->staffOrFail()]))
                ->after(fn () => $this->forget()),
            Action::make('payslip')->label(__('Payslip'))
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->visible(fn (): bool => $this->sheetOrNull() !== null && ! $this->isOpen())
                ->url(fn (): string => MyPay::payslipOf($this->payOrFail()), shouldOpenInNewTab: true),
            ActionGroup::make([
                GiveAdvanceAction::make()
                    ->record(fn (): ?Staff => $this->staff())
                    ->after(fn () => $this->forget()),
                SetPayAction::make()
                    ->record(fn (): ?Staff => $this->staff())
                    ->inMonth(fn (): CarbonImmutable => $this->monthShown())
                    ->after(function (): void {
                        $this->forget();

                        if ($this->sheetOrNull() === null) {
                            $this->redirect($this->everyone());
                        }
                    }),
                $this->sendBackAction(),
                $this->undoPaymentAction(),
            ]),
        ];
    }

    /**
     * Leave a repeating amount out of this month alone (ADR 0086).
     */
    private function leaveOutRepeatingAction(): Action
    {
        return Action::make('leaveOutRepeating')->label(__('Leave out this month'))
            ->icon(Heroicon::OutlinedXMark)
            ->color('gray')
            ->visible(fn (array $record): bool => $record['repeatingId'] !== null && ! $record['isLeftOut'] && $this->mayPrepare())
            ->action(fn (array $record, Action $action) => $this->try($action, fn () => $this->repeatingAmount($record)->leaveOut($this->monthShown())));
    }

    private function putBackRepeatingAction(): Action
    {
        return Action::make('putBackRepeating')->label(__('Count it'))
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(fn (array $record): bool => $record['repeatingId'] !== null && $record['isLeftOut'] && $this->mayPrepare())
            ->action(fn (array $record, Action $action) => $this->try($action, fn () => $this->repeatingAmount($record)->putBack($this->monthShown())));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function repeatingAmount(array $row): RepeatingAmount
    {
        return RepeatingAmount::query()->where('staff_id', $this->staffOrFail()->id)->findOrFail($row['repeatingId']);
    }

    private function changeAction(): Action
    {
        return Action::make('change')->label(__('Change'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::Medium)
            ->color('gray')
            ->modalHeading(fn (array $record): string => $record['what'])
            ->modalDescription(fn (array $record): string => __('Suggested: :amount.', ['amount' => $record['suggested']->format()]).' '.$record['from'])
            ->visible(fn (array $record): bool => $record['isSuggested'] && $this->mayPrepare())
            ->fillForm(fn (array $record): array => ['amount' => self::sizeOf($record['amount'] ?? $record['suggested'])->toDecimal(), 'note' => $record['note']])
            ->schema([
                TextInput::make('amount')
                    ->label(fn (array $record): string => $record['suggested']->isNegative() ? __('Amount to take off') : __('Amount to add'))
                    ->required()
                    ->prefix('ETB')
                    ->rules(fn (): array => [new ValidMoneyAmount]),
                TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('Agreed on the phone'))
                    ->helperText(__('Shows on their payslip.')),
            ])
            ->action(fn (array $data, array $record, Action $action) => $this->decide($record, Money::of((string) $data['amount']), $data['note'] ?? null, $action));
    }

    private function addAmountAction(): Action
    {
        return Action::make('addAmount')->label(__('Add an amount'))
            ->icon(Heroicon::OutlinedPlus)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedPlus)
            ->modalWidth(Width::Large)
            ->modalDescription(__('Something this month alone: a bonus, or the price of a lost key.'))
            ->visible(fn (): bool => $this->mayPrepare())
            ->fillForm(['kind' => PayLineKind::Addition->value, 'is_taxed' => true])
            ->schema([
                ToggleButtons::make('kind')->label(__('It is'))
                    ->required()
                    ->inline()
                    ->live()
                    ->options([PayLineKind::Addition->value => __('Added to the pay'), PayLineKind::Deduction->value => __('Taken off the pay')]),
                TextInput::make('amount')->label(__('Amount'))
                    ->required()
                    ->prefix('ETB')
                    ->placeholder('500')
                    ->rules(fn (): array => [new ValidMoneyAmount]),
                TextInput::make('reason')->label(__('Reason'))
                    ->required()
                    ->maxLength(200)
                    ->placeholder(__('Holiday bonus'))
                    ->helperText(__('Shows on their payslip.')),
                Toggle::make('is_taxed')->label(__('Income tax is taken from it'))
                    ->visible(fn (Get $get): bool => $get('kind') === PayLineKind::Addition->value && PaySettings::of(app(CurrentOrganization::class)->get())->takes_tax),
            ])
            ->action(fn (array $data, Action $action) => $this->try($action, fn () => MonthPay::addLine(
                $this->staffOrFail(),
                $this->monthShown(),
                PayLineKind::from((string) $data['kind']),
                Money::of((string) $data['amount']),
                (string) $data['reason'],
                (bool) ($data['is_taxed'] ?? true),
                app(CurrentStaff::class)->get(),
            )));
    }

    private function sendBackAction(): Action
    {
        return Action::make('sendBack')->label(__('Send back'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::Medium)
            ->modalDescription(__('It can be changed again, and its amounts are worked out afresh. What was decided and typed stays.'))
            ->visible(fn (): bool => in_array($this->sheetOrNull()?->status, [MonthPayStatus::Waiting, MonthPayStatus::Approved], true) && ! $this->isInABankFile() && Gate::allows('approvePay', MonthPay::class))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(200)->rows(2)->placeholder(__('The bonus is missing')),
            ])
            ->action(fn (array $data, Action $action) => $this->try($action, fn () => $this->payOrFail()->sendBack(app(CurrentStaff::class)->get(), (string) $data['reason']), __('Sent back.')));
    }

    private function undoPaymentAction(): Action
    {
        return Action::make('undoPayment')->label(__('Not paid after all'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::Medium)
            ->modalDescription(__('For pay marked paid by mistake: its expense is voided, and it waits to be paid again.'))
            ->visible(fn (): bool => $this->sheetOrNull()?->status === MonthPayStatus::Paid && Gate::allows('approvePay', MonthPay::class))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(200)->rows(2)->placeholder(__('The transfer failed')),
            ])
            ->action(fn (array $data, Action $action) => $this->try($action, fn () => $this->payOrFail()->undoPayment(app(CurrentStaff::class)->get(), (string) $data['reason']), __('Undone.')));
    }

    /**
     * The advances they were given and what is left to take back.
     */
    private function advancesSection(): Section
    {
        return Section::make(__('Advances'))
            ->key('advances')
            ->icon(Heroicon::OutlinedForward)
            ->visible(fn (): bool => $this->advances()->isNotEmpty())
            ->headerActions([
                Action::make('cancelAdvance')->label(__('Cancel an advance'))
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->modalIcon(Heroicon::OutlinedXMark)
                    ->modalWidth(Width::Medium)
                    ->modalDescription(__('For one recorded by mistake, before any of it was taken back. Its expense is voided too.'))
                    ->visible(fn (): bool => Gate::allows('approvePay', MonthPay::class))
                    ->schema(fn (): array => [
                        Select::make('advance_id')->label(__('Advance'))
                            ->required()
                            ->native(false)
                            ->options($this->advances()->mapWithKeys(fn (SalaryAdvance $advance): array => [$advance->id => self::describe($advance)])->all()),
                        Textarea::make('reason')->label(__('Reason'))->required()->maxLength(200)->rows(2)->placeholder(__('Never handed over')),
                    ])
                    ->action(fn (array $data, Action $action) => $this->try($action, fn () => $this->advances()->firstOrFail(fn (SalaryAdvance $advance): bool => $advance->id === (int) $data['advance_id'])->cancel(app(CurrentStaff::class)->get(), (string) $data['reason']), __('Advance cancelled.'))),
            ])
            ->schema([
                TextEntry::make('advances')->hiddenLabel()
                    ->state(fn (): array => $this->advances()->map(fn (SalaryAdvance $advance): string => self::describe($advance))->values()->all())
                    ->listWithLineBreaks()
                    ->bulleted(),
                TextEntry::make('advances_left')->label(__('Still to take back'))
                    ->state(fn (): string => SalaryAdvance::leftOf([$this->staffOrFail()->id])[$this->staffOrFail()->id]->format())
                    ->helperText(__('After the months approved so far.'))
                    ->weight(FontWeight::Bold),
            ]);
    }

    /**
     * Their advances not cancelled, newest first.
     *
     * @return Collection<int, SalaryAdvance>
     */
    private function advances(): Collection
    {
        $staff = $this->staff();

        return $staff === null ? new Collection : SalaryAdvance::query()->running()->where('staff_id', $staff->id)->orderByDesc('given_on')->orderByDesc('id')->get()->toBase();
    }

    /**
     * "3,000.00 ETB on 20 Nov 2026, taken back over 3 months".
     */
    private static function describe(SalaryAdvance $advance): string
    {
        return trans_choice('{1} :amount on :date, taken back in 1 month|[2,*] :amount on :date, taken back over :count months', $advance->months, ['amount' => $advance->amount->format(), 'date' => Dates::short($advance->given_on)])
            .($advance->note === null ? '' : " ({$advance->note})");
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function decide(array $row, Money $amount, ?string $note, Action $action): void
    {
        $this->try($action, fn () => MonthPay::decide($this->staffOrFail(), $this->monthShown(), PayLineKind::from($row['kind']), $amount, app(CurrentStaff::class)->get(), $note));
    }

    /**
     * Make a change to the month, or say why it can't be made.
     *
     * @param  Closure(): mixed  $change
     */
    private function try(Action $action, Closure $change, ?string $done = null): void
    {
        try {
            $change();
        } catch (PayRefused $refusal) {
            Refusals::halt($action, $refusal);
        }

        $this->forget();
        Notification::make()->success()->title($done ?? __('Saved.'))->send();
    }

    /**
     * What counts and what is only suggested, in a payslip's order.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $sheet = $this->sheet();
        $counted = array_map(fn (SheetLine $line): PayLineKind => $line->kind, $sheet->lines);
        $rows = [
            ...array_map(fn (SheetLine $line): array => $this->rowOfLine($line, $sheet->suggestionOf($line->kind)), $sheet->lines),
            ...array_map($this->rowOfSuggestion(...), array_filter($sheet->suggestions, fn (Suggestion $suggestion): bool => ! in_array($suggestion->kind, $counted, true))),
            ...array_map($this->rowOfOneLeftOut(...), $this->isOpen() ? RepeatingAmount::leftOutOf($this->monthShown(), $sheet->staffId) : []),
        ];
        $order = array_flip(array_map(fn (PayLineKind $kind): string => $kind->value, PayLineKind::cases()));
        usort($rows, fn (array $one, array $other): int => $order[$one['kind']] <=> $order[$other['kind']]);

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOfLine(SheetLine $line, ?Suggestion $suggestion): array
    {
        [$state, $color] = match (true) {
            $line->kind->isTyped() => [__('Typed in'), 'info'],
            $line->kind->isStatutory() => [__('By law'), 'gray'],
            $line->kind->isRepeating() => [__('Every month'), 'gray'],
            $suggestion === null => [__('By itself'), 'gray'],
            $suggestion->amount->equals($line->amount) => [__('Accepted'), 'success'],
            default => [__('Changed by hand'), 'info'],
        };

        $repeatingId = $line->kind->isRepeating() ? (int) ($line->details['repeating_amount_id'] ?? 0) : null;

        return [
            '__key' => $line->kind->value.match (true) {
                $line->kind->isTyped() => "-{$line->id}",
                $repeatingId !== null => "-{$repeatingId}",
                default => '',
            },
            'kind' => $line->kind->value,
            'what' => __($line->kind->label()),
            'from' => PayText::from($line->kind, $line->details),
            'note' => $line->note,
            'state' => $state,
            'color' => $color,
            'suggested' => $suggestion?->amount,
            'amount' => $line->amount,
            'isSuggested' => $suggestion !== null,
            'isToDecide' => false,
            'isLeftOut' => false,
            'lineId' => $line->kind->isTyped() ? $line->id : null,
            'repeatingId' => $repeatingId,
        ];
    }

    /**
     * One that doesn't count: nobody decided it, or it was left out.
     *
     * @return array<string, mixed>
     */
    private function rowOfSuggestion(Suggestion $suggestion): array
    {
        return [
            '__key' => $suggestion->kind->value,
            'kind' => $suggestion->kind->value,
            'what' => __($suggestion->kind->label()),
            'from' => PayText::from($suggestion->kind, $suggestion->details),
            'note' => null,
            'state' => match (true) {
                ! $suggestion->isUndecided() => __('Left out'),
                $suggestion->changedSinceDecided => __('Changed: decide again'),
                default => __('To decide'),
            },
            'color' => $suggestion->isUndecided() ? 'warning' : 'gray',
            'suggested' => $suggestion->amount,
            'amount' => null,
            'isSuggested' => true,
            'isToDecide' => true,
            'isLeftOut' => ! $suggestion->isUndecided(),
            'lineId' => null,
            'repeatingId' => null,
        ];
    }

    /**
     * A repeating amount left out of this month.
     *
     * @return array<string, mixed>
     */
    private function rowOfOneLeftOut(RepeatingAmount $amount): array
    {
        return [
            '__key' => "{$amount->kind->value}-{$amount->id}",
            'kind' => $amount->kind->value,
            'what' => __($amount->kind->label()),
            'from' => null,
            'note' => $amount->name,
            'state' => __('Left out'),
            'color' => 'gray',
            'suggested' => null,
            'amount' => null,
            'isSuggested' => false,
            'isToDecide' => false,
            'isLeftOut' => true,
            'lineId' => null,
            'repeatingId' => $amount->id,
        ];
    }

    /**
     * @param  Closure(): string  $state
     */
    private function fact(string $name, string $label, Closure $state): TextEntry
    {
        return TextEntry::make($name)->label($label)->state($state);
    }

    /**
     * The amount without its sign, as staff type it.
     */
    private static function sizeOf(Money $amount): Money
    {
        return $amount->isNegative() ? $amount->negate() : $amount;
    }

    /**
     * @return list<string>
     */
    private function warnings(): array
    {
        $staff = $this->staff();

        return $staff === null || ! $this->isOpen()
            ? []
            : PayWarnings::inFull($this->sheet(), SalariesElsewhere::naming(new Collection([$staff]), $this->monthShown())[$staff->id] ?? null);
    }

    /**
     * "Approved by Selam on 2 Dec 2026", or who sent it.
     */
    private function whoAndWhen(): ?string
    {
        $pay = $this->pay();
        $timezone = app(CurrentOrganization::class)->get()->timezone;

        return match (true) {
            $pay === null => null,
            $pay->paid_on !== null => __('On :date', ['date' => Dates::short($pay->paid_on)]).($pay->expense_id === null ? '' : ', '.Badges::label($pay->paid_method)),
            $pay->approved_at !== null => __('By :name, :when', ['name' => (string) $pay->approvedBy?->user?->name, 'when' => Dates::asDateTime($timezone)($pay->approved_at)]),
            $pay->sent_at !== null => __('Sent by :name, :when', ['name' => (string) $pay->sentBy?->user?->name, 'when' => Dates::asDateTime($timezone)($pay->sent_at)]),
            default => null,
        };
    }

    private function isInABankFile(): bool
    {
        return $this->sheetOrNull()?->status === MonthPayStatus::Approved && in_array($this->staffOrFail()->id, BankFileLine::staffWaitingIn($this->monthShown()), true);
    }

    private function gymsPension(): ?string
    {
        $pension = $this->sheet()->owedToTheAuthorities()['gym_pension'];

        return $pension->isZero() ? null : __('The gym adds :amount to their pension.', ['amount' => $pension->format()]);
    }

    private function isOpen(): bool
    {
        return in_array($this->sheetOrNull()?->status, [MonthPayStatus::Preparing, MonthPayStatus::Waiting], true);
    }

    private function mayPrepare(): bool
    {
        return $this->isOpen() && Gate::allows('setPay', [MonthPay::class, $this->staffOrFail()]);
    }

    /**
     * The person, when the staff member may see their pay.
     */
    private function staff(): ?Staff
    {
        if ($this->staff?->id !== $this->person) {
            $found = $this->person === null ? null : Staff::query()->withTrashed()->with('user')->find($this->person);
            $this->staff = $found !== null && Gate::allows('seePayOf', [MonthPay::class, $found]) ? $found : null;
        }

        return $this->staff;
    }

    private function staffOrFail(): Staff
    {
        return $this->staff() ?? abort(404);
    }

    private function sheetOrNull(): ?PaySheet
    {
        $staff = $this->staff();

        return $this->sheet ??= $staff === null ? null : app(PaySheets::class)->for($staff, $this->monthShown(), CarbonImmutable::now());
    }

    private function sheet(): PaySheet
    {
        return $this->sheetOrNull() ?? abort(404);
    }

    private function pay(): ?MonthPay
    {
        $id = $this->sheet()->id;

        return $id === null ? null : MonthPay::query()->with(['sentBy.user', 'approvedBy.user'])->find($id);
    }

    private function payOrFail(): MonthPay
    {
        return $this->pay() ?? abort(404);
    }

    private function forget(): void
    {
        $this->sheet = null;
        $this->flushCachedTableRecords();
    }

    private function monthShown(): CarbonImmutable
    {
        return Months::chosen($this->month, app(CurrentOrganization::class)->get()->today());
    }

    /**
     * The address of everyone's pay in the month.
     */
    private function everyone(): string
    {
        return StaffPay::getUrl(['filters' => ['month' => ['value' => $this->monthShown()->format('Y-m')]]]);
    }
}
