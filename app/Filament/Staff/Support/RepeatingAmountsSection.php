<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\Refusals;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Someone's allowances and deductions that repeat every month (ADR 0086), on
 * the page of their pay: what runs now or later, and starting, changing and
 * stopping one. They may change while the month shown is approved, as long as
 * the months they change are not.
 */
final class RepeatingAmountsSection
{
    private const TAX_ALL = 'all';

    private const TAX_PART = 'part';

    private const TAX_NONE = 'none';

    /** Chosen as a last month: none, or never having started. */
    private const CARRIES_ON = 'carries_on';

    private const TAKEN_AWAY = 'taken_away';

    /**
     * Looked up once, and again after a change.
     *
     * @var Collection<int, RepeatingAmount>|null
     */
    private ?Collection $running = null;

    /**
     * @param  Closure(): Staff  $person
     * @param  Closure(): CarbonImmutable  $month  the month the page shows
     * @param  Closure(): void  $changed
     */
    private function __construct(private readonly Closure $person, private readonly Closure $month, private readonly Closure $changed) {}

    /**
     * @param  Closure(): Staff  $person
     * @param  Closure(): CarbonImmutable  $month  the month the page shows
     * @param  Closure(): void  $changed  called after a change
     */
    public static function make(Closure $person, Closure $month, Closure $changed): Section
    {
        return (new self($person, $month, $changed))->section();
    }

    private function section(): Section
    {
        return Section::make(__('Repeating amounts'))
            ->key('repeating')
            ->description(__('Added to their pay or taken off it every month, until you stop it.'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->visible(fn (): bool => $this->mayChange() || $this->running()->isNotEmpty())
            ->headerActions([$this->startAction(), $this->changeAction(), $this->stopAction()])
            ->schema([
                TextEntry::make('repeating_amounts')->label(__('Repeating amounts'))->hiddenLabel()
                    ->state(fn (): array => $this->running()->map(self::describe(...))->values()->all())
                    ->placeholder(__('None yet: a transport allowance, for example, or money for a uniform.'))
                    ->listWithLineBreaks()
                    ->bulleted(),
            ]);
    }

    private function startAction(): Action
    {
        return Action::make('startRepeating')->label(__('Add'))
            ->icon(Heroicon::OutlinedPlus)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedArrowPath)
            ->modalWidth(Width::Large)
            ->modalHeading(__('A repeating amount'))
            ->modalDescription(__('It counts by itself every month from the one you choose.'))
            ->visible(fn (): bool => $this->mayChange() && app(Packages::class)->includes(Feature::StaffPay))
            ->fillForm(fn (): array => ['kind' => PayLineKind::Allowance->value, 'taxed' => self::TAX_ALL, 'first_month' => $this->firstOpenMonth(($this->month)())])
            ->schema(fn (): array => [
                ToggleButtons::make('kind')->label(__('It is'))
                    ->required()
                    ->inline()
                    ->live()
                    ->options([PayLineKind::Allowance->value => __('Added to the pay'), PayLineKind::RepeatingDeduction->value => __('Taken off the pay')]),
                Grid::make(2)->schema([
                    TextInput::make('name')->label(__('What it is for'))
                        ->required()
                        ->maxLength(RepeatingAmount::LONGEST_NAME)
                        ->placeholder(fn (Get $get): string => self::isAllowance($get) ? __('Transport') : __('Uniform'))
                        ->helperText(__('Shows on their payslip.')),
                    self::amountField(),
                ]),
                ...self::taxFields(self::isAllowance(...)),
                Grid::make(2)->schema([
                    Select::make('first_month')->label(__('First month it counts'))
                        ->required()
                        ->native(false)
                        ->live()
                        ->options(PayText::monthsToStart()),
                    Select::make('last_month')->label(__('Last month it counts'))
                        ->native(false)
                        ->placeholder(__('Until you stop it'))
                        ->options(fn (Get $get): array => array_filter(PayText::monthsToStart(), fn (string $month): bool => $month >= (string) $get('first_month'), ARRAY_FILTER_USE_KEY)),
                ]),
            ])
            ->action(fn (array $data, Action $action) => $this->try($action, fn (): RepeatingAmount => RepeatingAmount::start(
                ($this->person)(),
                PayLineKind::from((string) $data['kind']),
                (string) $data['name'],
                Money::of((string) $data['amount']),
                self::untaxed($data),
                CarbonImmutable::parse((string) $data['first_month']),
                blank($data['last_month'] ?? null) ? null : CarbonImmutable::parse((string) $data['last_month']),
                app(CurrentStaff::class)->get(),
            )));
    }

    private function changeAction(): Action
    {
        return Action::make('changeRepeating')->label(__('Change'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::Large)
            ->modalHeading(__('Change a repeating amount'))
            ->modalDescription(__('Months before the one you choose keep what they had.'))
            ->visible(fn (): bool => $this->mayChange() && $this->running()->isNotEmpty() && app(Packages::class)->includes(Feature::StaffPay))
            ->fillForm(fn (): array => $this->asItIs($this->running()->first()))
            ->schema(fn (): array => [
                $this->whichField()->afterStateUpdated(function (mixed $state, Set $set): void {
                    foreach ($this->asItIs($this->running()->find($state)) as $field => $value) {
                        $set($field, $value);
                    }
                }),
                self::amountField(),
                ...self::taxFields(fn (Get $get): bool => $this->running()->find($get('repeating_id'))?->kind === PayLineKind::Allowance),
                Select::make('from')->label(__('Changes from'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => $this->monthsOf($this->running()->find($get('repeating_id')))),
            ])
            ->action(fn (array $data, Action $action) => $this->try($action, fn (): RepeatingAmount => $this->running()->findOrFail((int) $data['repeating_id'])->changeFrom(
                CarbonImmutable::parse((string) $data['from']),
                Money::of((string) $data['amount']),
                self::untaxed($data),
                app(CurrentStaff::class)->get(),
            )));
    }

    private function stopAction(): Action
    {
        return Action::make('stopRepeating')->label(__('Stop'))
            ->icon(Heroicon::OutlinedStop)
            ->color('danger')
            ->modalIcon(Heroicon::OutlinedStop)
            ->modalWidth(Width::Medium)
            ->modalHeading(__('Stop a repeating amount'))
            ->modalDescription(__('Say the last month it counts in. Months approved already keep it.'))
            ->visible(fn (): bool => $this->mayChange() && $this->running()->isNotEmpty())
            ->fillForm(fn (): array => ['repeating_id' => $this->running()->first()?->id])
            ->schema(fn (): array => [
                $this->whichField()->afterStateUpdated(fn (Set $set) => $set('last_month', null)),
                Select::make('last_month')->label(__('Last month it counts'))
                    ->required()
                    ->native(false)
                    ->options(fn (Get $get): array => $this->lastMonthsOf($this->running()->find($get('repeating_id')))),
            ])
            ->action(function (array $data, Action $action): void {
                $amount = $this->running()->findOrFail((int) $data['repeating_id']);

                $this->try($action, fn () => $amount->stopAfter(match ((string) $data['last_month']) {
                    self::CARRIES_ON => null,
                    self::TAKEN_AWAY => $amount->first_month->subMonth(),
                    default => CarbonImmutable::parse((string) $data['last_month']),
                }, app(CurrentStaff::class)->get()));
            });
    }

    private function whichField(): Select
    {
        return Select::make('repeating_id')->label(__('Which one'))
            ->required()
            ->native(false)
            ->live()
            ->options(fn (): array => $this->running()->mapWithKeys(fn (RepeatingAmount $amount): array => [$amount->id => self::describe($amount)])->all());
    }

    private static function amountField(): TextInput
    {
        return TextInput::make('amount')->label(__('For a month'))
            ->required()
            ->prefix('ETB')
            ->placeholder('1,000')
            ->live(onBlur: true)
            ->rules(fn (): array => [new ValidMoneyAmount]);
    }

    /**
     * How much of an allowance income tax is taken from, for a gym that
     * takes it.
     *
     * @param  Closure(Get): bool  $isAllowance
     * @return list<Component>
     */
    private static function taxFields(Closure $isAllowance): array
    {
        $takesTax = PaySettings::of(app(CurrentOrganization::class)->get())->takes_tax;

        return [
            ToggleButtons::make('taxed')->label(__('Income tax is taken from'))
                ->inline()
                ->live()
                ->required()
                ->visible(fn (Get $get): bool => $takesTax && $isAllowance($get))
                ->options([self::TAX_ALL => __('All of it'), self::TAX_PART => __('A part of it'), self::TAX_NONE => __('None of it')])
                ->helperText(__('Your accountant knows how much of each allowance the law leaves untaxed.')),
            TextInput::make('untaxed')->label(__('Untaxed part'))
                ->prefix('ETB')
                ->placeholder('600')
                ->live(onBlur: true)
                ->required()
                ->visible(fn (Get $get): bool => $takesTax && $isAllowance($get) && $get('taxed') === self::TAX_PART)
                ->rules(fn (): array => [new ValidMoneyAmount])
                ->helperText(fn (Get $get): ?string => self::taxedInWords($get('amount'), $get('untaxed'))),
        ];
    }

    /**
     * "Income tax is taken from 400.00 ETB of it."
     */
    private static function taxedInWords(mixed $amount, mixed $untaxed): ?string
    {
        try {
            $taxed = Money::of(is_scalar($amount) ? (string) $amount : '')->subtract(Money::of(is_scalar($untaxed) ? (string) $untaxed : ''));
        } catch (InvalidArgumentException) {
            return null;
        }

        return $taxed->isNegative() ? null : __('Income tax is taken from :amount of it.', ['amount' => $taxed->format()]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function untaxed(array $data): Money
    {
        return match ($data['taxed'] ?? self::TAX_ALL) {
            self::TAX_NONE => Money::of((string) $data['amount']),
            self::TAX_PART => Money::of((string) $data['untaxed']),
            default => Money::zero(),
        };
    }

    /**
     * What the form to change it starts with.
     *
     * @return array<string, mixed>
     */
    private function asItIs(?RepeatingAmount $amount): array
    {
        if ($amount === null) {
            return [];
        }

        $months = $this->monthsOf($amount);
        $shown = $this->firstOpenMonth(($this->month)());

        return [
            'repeating_id' => $amount->id,
            'amount' => $amount->amount->toDecimal(),
            'taxed' => match (true) {
                $amount->untaxed->isZero() => self::TAX_ALL,
                $amount->untaxed->equals($amount->amount) => self::TAX_NONE,
                default => self::TAX_PART,
            },
            'untaxed' => $amount->untaxed->isZero() ? null : $amount->untaxed->toDecimal(),
            'from' => isset($months[$shown]) ? $shown : array_key_first($months),
        ];
    }

    /**
     * The months it may change from.
     *
     * @return array<string, string>
     */
    private function monthsOf(?RepeatingAmount $amount): array
    {
        return $amount === null ? [] : array_filter(
            [$amount->first_month->toDateString() => Dates::month($amount->first_month), ...PayText::monthsToStart()],
            fn (string $month): bool => $amount->runsIn(CarbonImmutable::parse($month)) && ! $this->isApproved($month),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * What may be chosen as its last month.
     *
     * @return array<string, string>
     */
    private function lastMonthsOf(?RepeatingAmount $amount): array
    {
        if ($amount === null) {
            return [];
        }

        $first = $amount->first_month->toDateString();
        $months = array_filter([$first => Dates::month($amount->first_month), ...PayText::monthsToStart()], fn (string $month): bool => $month >= $first, ARRAY_FILTER_USE_KEY);

        return [
            ...$months,
            ...($amount->last_month === null ? [] : [self::CARRIES_ON => __('None: it carries on')]),
            ...($this->isApproved($first) ? [] : [self::TAKEN_AWAY => __('It was a mistake: take it away')]),
        ];
    }

    /**
     * The first month from the one shown whose pay may still change.
     */
    private function firstOpenMonth(CarbonImmutable $month): string
    {
        $month = $month->max(PayTerms::earliestStart(app(CurrentOrganization::class)->get()));

        while ($this->isApproved($month->toDateString())) {
            $month = $month->addMonth();
        }

        return $month->toDateString();
    }

    private function isApproved(string $month): bool
    {
        $first = CarbonImmutable::parse($month);

        return MonthPay::anyApproved(($this->person)()->id, $first, $first->addMonth());
    }

    /**
     * What counts in the month shown or after it, in the order it was started.
     *
     * @return Collection<int, RepeatingAmount>
     */
    private function running(): Collection
    {
        $month = ($this->month)()->toDateString();

        return $this->running ??= RepeatingAmount::query()
            ->where('staff_id', ($this->person)()->id)
            ->where(fn ($query) => $query->whereNull('last_month')->orWhere('last_month', '>=', $month))
            ->orderBy('name')
            ->orderBy('first_month')
            ->orderBy('id')
            ->get();
    }

    /**
     * "Transport: +1,000.00 ETB, 600.00 ETB untaxed, from Nov 2026 to May 2027".
     */
    private static function describe(RepeatingAmount $amount): string
    {
        return $amount->name.': '.implode(', ', array_filter([
            ($amount->kind === PayLineKind::Allowance ? '+' : '−').$amount->amount->format(),
            $amount->untaxed->isZero() ? null : __(':amount untaxed', ['amount' => $amount->untaxed->format()]),
            $amount->last_month === null
                ? __('from :month', ['month' => Dates::month($amount->first_month)])
                : __('from :first to :last', ['first' => Dates::month($amount->first_month), 'last' => Dates::month($amount->last_month)]),
        ]));
    }

    private static function isAllowance(Get $get): bool
    {
        return $get('kind') === PayLineKind::Allowance->value;
    }

    private function mayChange(): bool
    {
        return Gate::allows('setPay', [MonthPay::class, ($this->person)()]);
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function try(Action $action, Closure $change): void
    {
        try {
            $change();
        } catch (PayRefused $refusal) {
            Refusals::halt($action, $refusal);
        }

        $this->running = null;
        ($this->changed)();
        Notification::make()->success()->title(__('Saved.'))->send();
    }
}
