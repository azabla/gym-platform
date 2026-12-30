<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Gyms;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Enums\GymBillStatus;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\GymBills;
use App\Domains\PlatformBilling\GymCharge;
use App\Domains\PlatformBilling\Models\GymInvoiceExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\PlanMove;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Filament\Admin\Resources\PlanRequests\PlanRequestResource;
use App\Filament\Admin\Resources\PlatformPlans\PlatformPlanResource;
use App\Filament\Admin\Support\AdminAccess;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * A gym's billing in the admin panel (ADR 0045): setting it up, changing its
 * plan or prices, extending its trial, and the section that shows it.
 */
final class GymBilling
{
    public const STATUS_COLORS = [
        'not_billed' => 'gray',
        'trial' => 'info',
        'paid_up' => 'success',
        'due' => 'warning',
        'overdue' => 'danger',
        'paused_unpaid' => 'danger',
    ];

    public static function setUpAction(Organization $gym): Action
    {
        return Action::make('setUpBilling')
            ->label('Set up billing')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('primary')
            ->authorize(AdminAccess::isFull(...))
            ->visible(fn (): bool => GymSubscription::of($gym) === null)
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalHeading(fn (): string => 'Bill '.$gym->name)
            ->modalDescription('Each invoice is issued 7 days before its period starts and is due on its first day. An unpaid invoice pauses the gym after its grace.')
            ->modalSubmitActionLabel('Start billing')
            ->schema([
                ...self::termsFields($gym, null),
                Radio::make('start')
                    ->label('Starts')
                    ->options(['trial' => 'After a free trial', 'date' => 'On a day I choose'])
                    ->default('trial')
                    ->inline()
                    ->live()
                    ->required(),
                TextInput::make('trial_days')
                    ->label('Free trial')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(GymSubscription::MOST_TRIAL_DAYS)
                    ->default(GymSubscription::DEFAULT_TRIAL_DAYS)
                    ->suffix('days')
                    ->visible(fn (Get $get): bool => $get('start') === 'trial')
                    ->required(fn (Get $get): bool => $get('start') === 'trial'),
                DatePicker::make('first_billing_day')
                    ->label('First billing day')
                    ->native(false)
                    ->default(fn (): string => $gym->today()->toDateString())
                    ->minDate(fn (): string => $gym->today()->toDateString())
                    ->helperText('The first period starts on this day; its invoice is issued at once if the day is less than a week away.')
                    ->visible(fn (Get $get): bool => $get('start') === 'date')
                    ->required(fn (Get $get): bool => $get('start') === 'date'),
            ])
            ->action(function (array $data, Action $action) use ($gym): void {
                try {
                    GymSubscription::start(
                        $gym,
                        self::termsFrom($data),
                        $data['start'] === 'trial' ? (int) $data['trial_days'] : 0,
                        $data['start'] === 'date' ? CarbonImmutable::parse((string) $data['first_billing_day']) : null,
                        self::admin(),
                    );
                } catch (BillingRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Billing set up.')->send();
            });
    }

    public static function changeAction(Organization $gym): Action
    {
        return Action::make('changeBilling')
            ->label('Change plan')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->authorize(AdminAccess::isFull(...))
            ->visible(fn (): bool => GymSubscription::of($gym) !== null)
            ->modalIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalHeading(fn (): string => 'Change how '.$gym->name.' is billed')
            ->modalDescription('The price applies from the next invoice. Invoices already issued stay as they are; void one to issue it again. New features open at once, and what the new plan lacks stays until the time already invoiced ends.')
            ->fillForm(fn (): array => self::formStateOf(GymSubscription::of($gym)))
            ->schema(fn (): array => self::termsFields($gym, GymSubscription::of($gym)))
            ->action(function (array $data, Action $action) use ($gym): void {
                $subscription = GymSubscription::of($gym);

                if ($subscription === null) {
                    return;
                }

                try {
                    $subscription->change(self::termsFrom($data), self::admin());
                } catch (BillingRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Plan changed. The price applies from the next invoice.')->send();
            });
    }

    public static function extendTrialAction(Organization $gym): Action
    {
        return Action::make('extendTrial')
            ->label('Extend trial')
            ->icon(Heroicon::OutlinedGift)
            ->color('gray')
            ->authorize(AdminAccess::isFull(...))
            ->visible(fn (): bool => GymSubscription::of($gym)?->isOnTrial($gym->today()) === true)
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalHeading('Extend the free trial')
            ->modalDescription(fn (): string => 'It ends on '.GymSubscription::of($gym)?->trial_ends_on?->format('j M Y').' now. Billing starts the day after the new end.')
            ->schema([
                DatePicker::make('until')
                    ->label('Trial ends on')
                    ->native(false)
                    ->required()
                    ->minDate(fn (): ?string => GymSubscription::of($gym)?->trial_ends_on?->addDay()->toDateString()),
            ])
            ->action(function (array $data, Action $action) use ($gym): void {
                try {
                    GymSubscription::of($gym)?->extendTrial($gym, CarbonImmutable::parse((string) $data['until']), self::admin());
                } catch (BillingRefused $refused) {
                    Notification::make()->danger()->title($refused->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Trial extended.')->send();
            });
    }

    /**
     * The billing section of the gym's page.
     */
    public static function section(): Section
    {
        return Section::make('Billing')
            ->description(fn (Organization $record): string => GymSubscription::of($record) === null
                ? 'Not billed. Set up billing to start sending invoices.'
                : 'Prices include VAT. Changes apply from the next invoice.')
            ->icon(Heroicon::OutlinedBanknotes)
            ->visible(AdminAccess::isFull(...))
            ->columns(['default' => 1, 'md' => 3])
            ->schema([
                TextEntry::make('bill_status')
                    ->label('Status')
                    ->state(fn (Organization $record): string => app(GymBills::class)->statusOf($record)->label())
                    ->badge()
                    ->color(fn (Organization $record): string => self::STATUS_COLORS[app(GymBills::class)->statusOf($record)->value]),
                TextEntry::make('bill_plan')
                    ->label('Plan')
                    ->state(fn (Organization $record): ?string => self::planLine(GymSubscription::of($record)))
                    ->placeholder('—'),
                TextEntry::make('bill_next_invoice')
                    ->label('Next invoice')
                    ->state(fn (Organization $record): ?string => self::nextInvoiceLine(GymSubscription::of($record)))
                    ->placeholder('—'),
                TextEntry::make('bill_asked_for')
                    ->label('Asked for')
                    ->state(fn (Organization $record): ?string => ($request = PlanRequest::waitingOf($record)) === null ? null : $request->plan->name.', on '.$request->created_at->setTimezone($record->timezone)->format('j M Y'))
                    ->url(fn (): string => PlanRequestResource::getUrl())
                    ->color('warning')
                    ->visible(fn (Organization $record): bool => PlanRequest::waitingOf($record) !== null),
                TextEntry::make('bill_trial')
                    ->label('Trial ends')
                    ->state(fn (Organization $record): ?string => GymSubscription::of($record)?->trial_ends_on?->format('j M Y'))
                    ->placeholder('No trial'),
                TextEntry::make('bill_grace')
                    ->label('Pauses after')
                    ->state(fn (Organization $record): ?string => ($subscription = GymSubscription::of($record)) === null ? null : $subscription->grace_days.' days unpaid')
                    ->placeholder('—'),
                TextEntry::make('bill_tin')
                    ->label('TIN')
                    ->state(fn (Organization $record): ?string => GymSubscription::of($record)?->tin)
                    ->placeholder('Not given'),
            ]);
    }

    /**
     * The plan and terms fields, shared by setting up and changing.
     *
     * @return list<mixed>
     */
    public static function termsFields(Organization $gym, ?GymSubscription $current): array
    {
        return [
            Select::make('plan')
                ->label('Plan')
                ->options(fn (): array => self::planOptions($current))
                ->native(false)
                ->required()
                ->live(),
            Select::make('months_per_invoice')
                ->label('Each invoice covers')
                ->options(fn (Get $get): array => self::monthOptions($get))
                ->default(1)
                ->native(false)
                ->required()
                ->live(),
            TextInput::make('monthly_price_override')
                ->label('Negotiated price, a month, first branch')
                ->prefix('ETB')
                ->placeholder(fn (Get $get): string => self::plan($get)?->monthly_price->toDecimal() ?? '')
                ->helperText('Leave empty to use the plan\'s price.')
                ->live(onBlur: true)
                ->rules([new ValidMoneyAmount]),
            TextInput::make('extra_branch_price_override')
                ->label('Negotiated price, a month, each extra branch')
                ->prefix('ETB')
                ->placeholder(fn (Get $get): string => self::plan($get)?->extra_branch_price->toDecimal() ?? '')
                ->helperText('Leave empty to use the plan\'s price.')
                ->live(onBlur: true)
                ->rules([new ValidMoneyAmount]),
            TextInput::make('grace_days')
                ->label('Pauses after')
                ->integer()
                ->minValue(0)
                ->maxValue(SubscriptionTerms::MOST_GRACE_DAYS)
                ->default(SubscriptionTerms::DEFAULT_GRACE_DAYS)
                ->suffix('days unpaid')
                ->helperText('Days after the due day before an unpaid invoice pauses the gym.')
                ->required(),
            TextInput::make('tin')
                ->label('Gym\'s TIN')
                ->placeholder('0012345678')
                ->regex('/^\d{10}$/')
                ->validationMessages(['regex' => 'A TIN is 10 digits.'])
                ->helperText('Optional. Shown on its invoices.'),
            TextEntry::make('bill_preview')
                ->label('Its next invoice')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('gray')
                ->state(fn (Get $get): string => self::previewOf($gym, $get)),
            TextEntry::make('package_preview')
                ->label('What the gym has')
                ->icon(Heroicon::OutlinedPuzzlePiece)
                ->color('gray')
                ->listWithLineBreaks()
                ->state(fn (Get $get): array => self::whatChanges($gym, $current, $get)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function termsFrom(array $data): SubscriptionTerms
    {
        return new SubscriptionTerms(
            plan: PlatformPlan::query()->findOrFail((int) $data['plan']),
            monthlyPriceOverride: filled($data['monthly_price_override'] ?? null) ? Money::of((string) $data['monthly_price_override']) : null,
            extraBranchPriceOverride: filled($data['extra_branch_price_override'] ?? null) ? Money::of((string) $data['extra_branch_price_override']) : null,
            monthsPerInvoice: (int) $data['months_per_invoice'],
            graceDays: (int) ($data['grace_days'] ?? SubscriptionTerms::DEFAULT_GRACE_DAYS),
            tin: filled($data['tin'] ?? null) ? (string) $data['tin'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function formStateOf(?GymSubscription $subscription): array
    {
        if ($subscription === null) {
            return [];
        }

        return [
            'plan' => $subscription->platform_plan_id,
            'months_per_invoice' => $subscription->months_per_invoice,
            'monthly_price_override' => $subscription->monthly_price_override_minor === null ? null : Money::ofMinor($subscription->monthly_price_override_minor, $subscription->currency)->toDecimal(),
            'extra_branch_price_override' => $subscription->extra_branch_price_override_minor === null ? null : Money::ofMinor($subscription->extra_branch_price_override_minor, $subscription->currency)->toDecimal(),
            'grace_days' => $subscription->grace_days,
            'tin' => $subscription->tin,
        ];
    }

    /**
     * Offered plans, and the gym's own plan even if it has been retired.
     *
     * @return array<int, string>
     */
    private static function planOptions(?GymSubscription $current): array
    {
        return PlatformPlan::query()
            ->where(function ($query) use ($current): void {
                $query->whereNull('retired_at');

                if ($current !== null) {
                    $query->orWhereKey($current->platform_plan_id);
                }
            })
            ->orderBy('monthly_price_minor')
            ->get()
            ->mapWithKeys(fn (PlatformPlan $plan): array => [(int) $plan->getKey() => $plan->name.' · '.$plan->monthly_price->format().' a month'.($plan->isRetired() ? ' (retired)' : '')])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function monthOptions(Get $get): array
    {
        $plan = self::plan($get);
        $options = [];

        foreach (GymCharge::MONTHS as $months) {
            $discount = $plan?->discountFor($months) ?? 0;
            $options[$months] = ($months === 1 ? '1 month' : $months.' months').($discount > 0 ? ' ('.$discount.'% off)' : '');
        }

        return $options;
    }

    private static function plan(Get $get): ?PlatformPlan
    {
        return is_numeric($get('plan')) ? PlatformPlan::query()->find((int) $get('plan')) : null;
    }

    /**
     * "3,000.00 ETB for 2 branches, 1 month (VAT inside: 391.30 ETB)", from the form.
     */
    private static function previewOf(Organization $gym, Get $get): string
    {
        $plan = self::plan($get);

        if ($plan === null || ! in_array((int) $get('months_per_invoice'), GymCharge::MONTHS, true)) {
            return 'Choose a plan to see what the gym pays.';
        }

        try {
            $monthly = filled($get('monthly_price_override')) ? Money::of((string) $get('monthly_price_override')) : $plan->monthly_price;
            $extra = filled($get('extra_branch_price_override')) ? Money::of((string) $get('extra_branch_price_override')) : $plan->extra_branch_price;
        } catch (InvalidMoneyAmount) {
            return 'Fill in the prices as amounts, such as 1,800.';
        }

        $months = (int) $get('months_per_invoice');
        $branches = max(1, Branch::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->count());
        $startsOn = GymSubscription::of($gym)?->next_period_starts_on->max($gym->today()) ?? $gym->today();
        $charge = new GymCharge($monthly, $extra, $branches, $months, $plan->discountFor($months), GymInvoiceExtra::totalOf(GymInvoiceExtra::linesFor($gym, $plan, $startsOn, $months)));

        return self::chargeLine($charge);
    }

    /**
     * What moving the gym onto the plan opens and ends, and when (ADR 0081).
     *
     * @return list<string>
     */
    private static function whatChanges(Organization $gym, ?GymSubscription $current, Get $get): array
    {
        $plan = self::plan($get);

        if ($plan === null) {
            return ['Choose a plan to see what the gym gets.'];
        }

        $move = PlanMove::of($gym, $plan);
        $lines = $move->opens === [] ? [] : ['Opens at once: '.self::named($move->opens).'.'];

        foreach ($move->endings() as $ending) {
            $when = match (true) {
                $current === null && $get('start') === 'trial' => 'when the trial ends',
                $current === null || $ending['last_day'] === null => 'at once',
                default => 'after '.$ending['last_day']->format('j M Y'),
            };
            $lines[] = 'Ends '.$when.': '.self::named($ending['features']).'.';
        }

        $lines[] = 'Limits: '.lcfirst(PlatformPlanResource::limitsLine($plan)).'.';

        foreach (Limit::cases() as $limit) {
            $most = $limit->isMonthly() ? null : $plan->limitOf($limit);
            $now = $most === null ? 0 : app(Packages::class)->countOf($limit, $gym);

            if ($most !== null && $now > $most) {
                $lines[] = sprintf('The gym is over a limit: %s, %d now. It keeps them but can\'t add more.', lcfirst($limit->label()), $now);
            }
        }

        return $lines;
    }

    /**
     * @param  array<int, Feature>  $features
     */
    private static function named(array $features): string
    {
        return implode(', ', array_map(fn (Feature $feature): string => $feature->label(), $features));
    }

    /**
     * What the gym has today and how much of its limits it uses, on its page.
     */
    public static function packageSection(): Section
    {
        return Section::make('What it has')
            ->description(fn (Organization $record): string => match (true) {
                GymSubscription::of($record) === null => 'It isn\'t billed, so it has every feature and no limits.',
                app(Packages::class)->of($record)->trialEndsOn !== null => 'It is on its free trial, so it has every feature, and no limits but its plan\'s SMS, until the trial ends.',
                default => 'From its plan and the extras below. What a smaller plan lacks stays until the time already invoiced ends.',
            })
            ->icon(Heroicon::OutlinedPuzzlePiece)
            ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
            ->schema([
                TextEntry::make('package_features')
                    ->label('Features')
                    ->columnSpanFull()
                    ->badge()
                    ->state(fn (Organization $record): array => self::featuresOf($record))
                    ->color(fn (string $state): string => match (true) {
                        str_contains($state, 'switched off') => 'gray',
                        str_contains($state, ' until ') => 'warning',
                        default => 'success',
                    })
                    ->placeholder('Only what every plan has'),
                TextEntry::make('package_missing')
                    ->label('Not included')
                    ->columnSpanFull()
                    ->badge()
                    ->color('gray')
                    ->state(fn (Organization $record): array => self::missingFrom($record))
                    ->placeholder('Nothing: it has everything'),
                ...array_map(fn (Limit $limit): TextEntry => TextEntry::make('package_'.$limit->value)
                    ->label($limit->label())
                    ->state(fn (Organization $record): string => self::useOf($limit, $record))
                    ->color(fn (Organization $record): ?string => app(Packages::class)->roomFor($limit, $record) === 0 ? 'danger' : null), Limit::cases()),
            ]);
    }

    /**
     * "Group classes", or "Group classes until 31 Jan 2027" when its plan doesn't include it.
     *
     * @return list<string>
     */
    private static function featuresOf(Organization $gym): array
    {
        $package = app(Packages::class)->inPlan($gym);

        return array_map(function (Feature $feature) use ($package, $gym): string {
            $end = $package->endOf($feature);

            return $feature->label().($end === null ? '' : ' until '.$end->format('j M Y')).(app(Packages::class)->isHidden($feature, $gym) ? ' (switched off by the gym)' : '');
        }, $package->features);
    }

    /**
     * @return list<string>
     */
    private static function missingFrom(Organization $gym): array
    {
        $package = app(Packages::class)->inPlan($gym);
        $missing = [];

        foreach (Feature::cases() as $feature) {
            if (! $package->includes($feature)) {
                $missing[] = $feature->label().(app(Packages::class)->isFinishing($feature, $gym) ? ' (finishing what it has)' : '');
            }
        }

        return $missing;
    }

    /**
     * "312 of 300", or "312, no limit".
     */
    private static function useOf(Limit $limit, Organization $gym): string
    {
        $most = app(Packages::class)->of($gym)->limitOf($limit);
        $now = number_format(app(Packages::class)->countOf($limit, $gym));

        return $most === null ? $now.', no limit' : $now.' of '.number_format($most);
    }

    /**
     * The platform admin signed in.
     */
    public static function admin(): User
    {
        return AdminAccess::admin();
    }

    public static function chargeLine(GymCharge $charge): string
    {
        return sprintf(
            '%s for %d %s, %d %s%s (VAT inside: %s)',
            $charge->total->format(),
            $charge->branches,
            $charge->branches === 1 ? 'branch' : 'branches',
            $charge->months,
            $charge->months === 1 ? 'month' : 'months',
            $charge->extras->isZero() ? '' : ', with '.$charge->extras->format().' for its extras',
            $charge->vat->format(),
        );
    }

    private static function planLine(?GymSubscription $subscription): ?string
    {
        if ($subscription === null) {
            return null;
        }

        return $subscription->plan->name
            .' · '.$subscription->monthlyPrice()->format().' a month'
            .($subscription->extraBranchPrice()->isZero() ? '' : ', '.$subscription->extraBranchPrice()->format().' each extra branch')
            .($subscription->hasNegotiatedPrices() ? ' (negotiated)' : '');
    }

    private static function nextInvoiceLine(?GymSubscription $subscription): ?string
    {
        if ($subscription === null) {
            return null;
        }

        return 'For the period from '.$subscription->next_period_starts_on->format('j M Y').': '.self::chargeLine($subscription->chargeNow());
    }

    /**
     * Statuses for the gym list's filter.
     *
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        $options = [];

        foreach (GymBillStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }
}
