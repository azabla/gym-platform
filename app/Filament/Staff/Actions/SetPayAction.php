<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Statutory\IncomeTax;
use App\Domains\Payroll\Statutory\Pension;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\PayText;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Set what a staff member is paid (ADR 0080): a monthly salary, an hourly
 * rate or their sessions only. Someone's first pay may start any day; a
 * change starts on the first of a month.
 */
class SetPayAction extends Action
{
    private ?Closure $month = null;

    public static function getDefaultName(): ?string
    {
        return 'setPay';
    }

    /**
     * The month the page shows, which the pay starts from unless changed.
     *
     * @param  Closure(): CarbonImmutable  $month
     */
    public function inMonth(Closure $month): static
    {
        $this->month = $month;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Set pay'))
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Staff $record): string => __('What :name is paid', ['name' => (string) $record->user?->name]))
            ->modalDescription(fn (Staff $record): ?string => self::soFar($record))
            ->visible(fn (Staff $record): bool => ! $record->trashed() && Gate::allows('setPay', [MonthPay::class, $record]))
            ->fillForm(fn (Staff $record): array => $this->startingWith($record))
            ->schema(fn (Staff $record): array => self::fields($record))
            ->action(function (array $data, Staff $record, Action $action): void {
                $basis = PayBasis::from((string) $data['basis']);
                $now = self::lastTermsOf($record);

                try {
                    PayTerms::setFor(
                        $record,
                        $basis,
                        $basis->hasAmount() ? Money::of((string) $data['amount']) : null,
                        CarbonImmutable::parse((string) $data['starts_on']),
                        (bool) ($data['takes_tax'] ?? $now->takes_tax ?? false),
                        (bool) ($data['takes_pension'] ?? $now->takes_pension ?? false),
                        app(CurrentStaff::class)->get(),
                    );
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Pay set for :name.', ['name' => (string) $record->user?->name]))->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function startingWith(Staff $person): array
    {
        $gym = app(CurrentOrganization::class)->get();
        $terms = self::lastTermsOf($person);
        $settings = PaySettings::of($gym);
        $shown = $this->month === null ? $gym->today()->startOfMonth() : ($this->month)();
        $starts = $shown->max(PayTerms::earliestStart($gym));

        while (MonthPay::anyApproved($person->id, $starts, $starts->addMonth())) {
            $starts = $starts->addMonth();
        }

        return [
            'basis' => $terms === null ? PayBasis::Monthly->value : $terms->basis->value,
            'amount' => $terms?->amount?->toDecimal(),
            'starts_on' => $starts->toDateString(),
            'takes_tax' => $terms === null ? $settings->takes_tax : $terms->takes_tax,
            'takes_pension' => $terms === null ? $settings->takes_pension : $terms->takes_pension,
        ];
    }

    /**
     * @return list<Component>
     */
    private static function fields(Staff $person): array
    {
        $gym = app(CurrentOrganization::class)->get();
        $settings = PaySettings::of($gym);
        $isPaidHere = self::isPaidHere($person);
        $hasAmount = fn (Get $get): bool => PayBasis::tryFrom((string) $get('basis'))?->hasAmount() === true;

        return [
            Select::make('basis')->label(__('How they are paid'))
                ->required()
                ->native(false)
                ->options(collect(PayBasis::cases())
                    ->reject(fn (PayBasis $basis): bool => ($basis === PayBasis::None && ! $isPaidHere) || ($basis === PayBasis::Hourly && ! app(Packages::class)->includes(Feature::Shifts)))
                    ->mapWithKeys(fn (PayBasis $basis): array => [$basis->value => __($basis->label())])->all())
                ->helperText($person->role === StaffRole::Trainer ? __('What they earn for sessions comes on top, at their pay on Trainer pay.') : null)
                ->live(),
            TextInput::make('amount')
                ->label(fn (Get $get): string => $get('basis') === PayBasis::Hourly->value ? __('For an hour') : __('For a month'))
                ->prefix('ETB')
                ->placeholder(fn (Get $get): string => $get('basis') === PayBasis::Hourly->value ? '60' : '8,000')
                ->helperText(fn (Get $get): string => $get('basis') === PayBasis::Hourly->value
                    ? __('Counted for the hours they were clocked in.')
                    : __('Before income tax and pension. A month they start or leave in counts the days they were here.'))
                ->visible($hasAmount)
                ->required($hasAmount)
                ->live(onBlur: true)
                ->rules(fn (): array => [new ValidMoneyAmount]),
            $isPaidHere
                ? Select::make('starts_on')->label(__('From'))
                    ->required()
                    ->native(false)
                    ->options(self::monthsToStart())
                    ->helperText(__('Months before it keep what they had.'))
                : DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()
                    ->label(__('From'))
                    ->required()
                    ->native(false)
                    ->displayFormat('j M Y')
                    ->minDate(PayTerms::earliestStart($gym)->toDateString())
                    ->maxDate(PayTerms::latestStart($gym)->toDateString())
                    ->helperText(__('The day they started, or the first of the month if they were here before.')),
            Grid::make(2)
                ->visible($settings->takes_tax || $settings->takes_pension)
                ->schema([
                    Toggle::make('takes_tax')->label(__('Take income tax'))->live()->visible($settings->takes_tax),
                    Toggle::make('takes_pension')->label(__('Take pension'))->live()->visible($settings->takes_pension),
                ]),
            TextEntry::make('take_home')->label(__('They take home'))
                ->visible(fn (Get $get): bool => ($settings->takes_tax || $settings->takes_pension) && $get('basis') === PayBasis::Monthly->value && self::typed($get('amount')) !== null)
                ->state(fn (Get $get): string => self::takeHome(self::typed($get('amount')) ?? Money::zero(), $settings->takes_tax && (bool) $get('takes_tax'), $settings->takes_pension && (bool) $get('takes_pension'))),
        ];
    }

    /**
     * "7,650.00 ETB a month: 1,650.00 ETB income tax and 700.00 ETB pension
     * taken off."
     */
    private static function takeHome(Money $salary, bool $takesTax, bool $takesPension): string
    {
        $month = app(CurrentOrganization::class)->get()->today()->startOfMonth();
        $tax = $takesTax ? IncomeTax::on($salary, $month) : Money::zero();
        $pension = $takesPension ? Pension::on($salary, $month)['person'] : Money::zero();

        return __(':net a month, after :tax income tax and :pension pension', [
            'net' => $salary->subtract($tax)->subtract($pension)->format(),
            'tax' => $tax->format(),
            'pension' => $pension->format(),
        ]);
    }

    private static function typed(mixed $amount): ?Money
    {
        try {
            return is_scalar($amount) && (string) $amount !== '' ? Money::of((string) $amount) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The first days pay may change on, as "2026-12-01" => "Dec 2026".
     *
     * @return array<string, string>
     */
    private static function monthsToStart(): array
    {
        $gym = app(CurrentOrganization::class)->get();
        $options = [];

        for ($month = PayTerms::earliestStart($gym); $month->lessThanOrEqualTo(PayTerms::latestStart($gym)); $month = $month->addMonth()) {
            $options[$month->toDateString()] = Dates::month($month);
        }

        return $options;
    }

    /**
     * What they are paid now, and any change set for later: "Now 8,000.00 ETB
     * a month. From Jan 2027: 9,000.00 ETB a month."
     */
    private static function soFar(Staff $person): ?string
    {
        $month = app(CurrentOrganization::class)->get()->today()->startOfMonth()->toDateString();
        $all = PayTerms::query()->where('staff_id', $person->id)->orderBy('month')->get();
        $now = $all->last(fn (PayTerms $terms): bool => $terms->month->toDateString() <= $month);

        $lines = $all->filter(fn (PayTerms $terms): bool => $terms->month->toDateString() > $month)
            ->map(fn (PayTerms $terms): string => __('From :month: :pay.', ['month' => Dates::month($terms->month), 'pay' => PayText::terms($terms->basis, $terms->amount)]))
            ->prepend($now === null ? null : __('Now: :pay.', ['pay' => PayText::terms($now->basis, $now->amount)]))
            ->filter();

        return $lines->isEmpty() ? null : $lines->implode(' ');
    }

    /**
     * What was last set for them, a change to come included.
     */
    private static function lastTermsOf(Staff $person): ?PayTerms
    {
        return PayTerms::query()->where('staff_id', $person->id)->orderByDesc('month')->first();
    }

    private static function isPaidHere(Staff $person): bool
    {
        $last = self::lastTermsOf($person);

        return $last !== null && $last->basis !== PayBasis::None;
    }
}
