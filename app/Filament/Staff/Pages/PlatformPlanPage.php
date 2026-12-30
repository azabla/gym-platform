<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\PlatformBilling\Enums\PlanRequestOutcome;
use App\Domains\PlatformBilling\Exceptions\PlanRequestRefused;
use App\Domains\PlatformBilling\GymCharge;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\PlanMove;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Notifications\GymSmsAllowance;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What the gym's platform plan includes, for its owners only (ADR 0081):
 * each feature and limit, what the platform's other plans have, and asking
 * for one of them. Everyone else simply doesn't see what isn't included.
 */
class PlatformPlanPage extends Page
{
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPuzzlePiece;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'Platform plan';

    protected static ?string $slug = 'platform-plan';

    public static function canAccess(): bool
    {
        return app(CurrentStaff::class)->get()->role === StaffRole::Owner;
    }

    public function content(Schema $schema): Schema
    {
        $gym = self::gym();
        $subscription = GymSubscription::of($gym);
        $request = PlanRequest::latestOf($gym);

        return $schema->components([
            self::requestSection($gym, $request),
            self::whatItHas($gym, $subscription),
            self::extras($gym),
            self::limits(),
            ...($subscription === null ? [] : [self::plans($gym, $subscription, $request)]),
        ]);
    }

    /**
     * The request waiting, or the last one when the platform declined it.
     */
    private static function requestSection(Organization $gym, ?PlanRequest $request): Section
    {
        $on = $request === null ? '' : Dates::long($request->created_at->setTimezone($gym->timezone));

        return Section::make(__('Your request'))
            ->key('request')
            ->icon(Heroicon::OutlinedHandRaised)
            ->visible($request !== null && ($request->isWaiting() || $request->outcome === PlanRequestOutcome::Declined))
            ->description(match (true) {
                $request === null => null,
                $request->isWaiting() => __('You asked for :plan on :date. The platform will answer, and you are told by SMS.', ['plan' => $request->plan->name, 'date' => $on]),
                default => __('You asked for :plan on :date, and the platform didn\'t accept it. You can ask again.', ['plan' => $request->plan->name, 'date' => $on]),
            })
            ->schema($request === null ? [] : [
                TextEntry::make('request_note')->label(__('Your note'))->state($request->note)->visible($request->isWaiting() && $request->note !== null),
                TextEntry::make('request_answer')->label(__('Why'))->state($request->decline_reason)->visible(! $request->isWaiting()),
            ])
            ->footerActions([
                Action::make('withdraw')
                    ->label(__('Take the request back'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (): bool => $request !== null && $request->isWaiting() && Gate::allows('update', $gym))
                    ->requiresConfirmation()
                    ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
                    ->modalDescription(__('Your plan stays as it is. You can ask for a plan again whenever you like.'))
                    ->action(function (Action $action) use ($gym): void {
                        self::orRefuse($action, fn () => PlanRequest::waitingOf($gym)?->withdraw());

                        Notification::make()->success()->title(__('Request taken back.'))->send();
                    })
                    // The page was put together before the change, so it is opened again.
                    ->successRedirectUrl(fn (): string => self::getUrl()),
            ]);
    }

    private static function whatItHas(Organization $gym, ?GymSubscription $subscription): Section
    {
        $trialEndsOn = app(Packages::class)->of($gym)->trialEndsOn;

        return Section::make($subscription === null ? __('What the gym has') : __('What the gym has on :plan', ['plan' => $subscription->plan->name]))
            ->description(match (true) {
                $subscription === null => __('The gym isn\'t billed by the platform yet, so it has everything.'),
                $trialEndsOn !== null => app(Packages::class)->of($gym)->limitOf(Limit::Sms) === null
                    ? __('The gym is on its free trial, so it has everything until :date.', ['date' => Dates::long($trialEndsOn)])
                    : __('The gym is on its free trial, so it has everything until :date, but the plan\'s number of SMS.', ['date' => Dates::long($trialEndsOn)]),
                default => __('Members, memberships, check-ins, payments, expenses, announcements and reports come with every plan. What isn\'t included is hidden from your staff; nothing you recorded is deleted.'),
            })
            ->icon(Heroicon::OutlinedPuzzlePiece)
            ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
            ->schema(array_map(fn (Feature $feature): TextEntry => TextEntry::make('feature_'.$feature->value)
                ->label(__($feature->label()))
                ->state(self::stateOf($feature, $gym))
                ->badge()
                ->color(self::colorOf($feature, $gym))
                ->helperText(__($feature->description())), Feature::cases()));
    }

    /**
     * What the platform added on top of the plan (ADR 0083).
     */
    private static function extras(Organization $gym): Section
    {
        $extras = GymExtra::runningAt($gym);

        return Section::make(__('Added on top of your plan'))
            ->key('extras')
            ->description(__('The platform gave these to your gym. One with a price is on your invoices, on a line of its own, while your plan doesn\'t include it.'))
            ->icon(Heroicon::OutlinedGift)
            ->visible($extras !== [])
            ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
            ->schema(array_map(fn (GymExtra $extra): TextEntry => TextEntry::make('extra_'.$extra->id)
                ->label($extra->name())
                ->state($extra->ends_on === null ? __('No end date') : __('Until :date', ['date' => Dates::long($extra->ends_on)]))
                ->badge()
                ->color($extra->ends_on === null ? 'success' : 'warning')
                ->helperText($extra->isFree() ? __('Free') : __(':amount a month', ['amount' => $extra->monthly_price->format()])), $extras));
    }

    private static function limits(): Section
    {
        $packages = app(Packages::class);

        return Section::make(__('How much of it you use'))
            ->description(__('At a limit nobody new can be added. Members you already have can always renew.'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
            ->schema(array_map(function (Limit $limit) use ($packages): TextEntry {
                $most = $packages->of()->limitOf($limit);
                $now = number_format($packages->countOf($limit));

                return TextEntry::make('limit_'.$limit->value)
                    ->label(__($limit->label()))
                    ->state($most === null ? __(':now, no limit', ['now' => $now]) : __(':now of :most', ['now' => $now, 'most' => number_format($most)]))
                    ->weight(FontWeight::SemiBold)
                    ->color($packages->roomFor($limit) === 0 ? 'danger' : null)
                    ->helperText($limit->isMonthly() ? self::aboutSms() : null);
            }, Limit::cases()));
    }

    /**
     * What counts, how many were held, and when the plan allows fewer.
     */
    private static function aboutSms(): string
    {
        $gym = self::gym();
        $held = GymSmsCounts::of([(int) $gym->getKey() => GymSmsAllowance::monthOf($gym)])[(int) $gym->getKey()]['held'];
        $next = GymSubscription::of($gym)?->plan->nextSmsLimit();

        return implode(' ', array_filter([
            __('This month. A long text counts as more than one. Sign-in codes don\'t count, and payment links always go.'),
            $held === 0 ? null : trans_choice('{1} 1 was held at the limit and isn\'t sent later.|[2,*] :count were held at the limit and aren\'t sent later.', $held, ['count' => number_format($held)]),
            $next === null ? null : __('From :date: :most SMS a month.', ['date' => Dates::long($next['from']), 'most' => number_format($next['most'])]),
        ]));
    }

    /**
     * The gym's plan and those offered, side by side, cheapest first.
     */
    private static function plans(Organization $gym, GymSubscription $subscription, ?PlanRequest $request): Section
    {
        $plans = PlatformPlan::query()
            ->where(fn ($query) => $query->whereNull('retired_at')->orWhereKey($subscription->platform_plan_id))
            ->orderBy('monthly_price_minor')
            ->orderBy('id')
            ->get();

        return Section::make(__('Plans'))
            ->description(__('Prices include VAT. Ask for a plan and the platform gets in touch: the price applies from your next invoice, new features open at once, and what a smaller plan lacks stays until the time you were invoiced for ends.'))
            ->icon(Heroicon::OutlinedRectangleStack)
            ->schema([
                Grid::make(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema($plans->map(fn (PlatformPlan $plan): Section => self::planCard($plan, $gym, $subscription, $request))->all()),
            ]);
    }

    private static function planCard(PlatformPlan $plan, Organization $gym, GymSubscription $subscription, ?PlanRequest $request): Section
    {
        $own = $subscription->platform_plan_id === $plan->getKey();
        $adds = array_filter($plan->features(), fn (Feature $feature): bool => ! in_array($feature, $subscription->plan->features(), true));
        $lacks = array_filter($subscription->plan->features(), fn (Feature $feature): bool => ! in_array($feature, $plan->features(), true));

        return Section::make($plan->name)
            ->key('plan-'.$plan->getKey())
            ->description($own ? __('Your plan') : null)
            ->icon($own ? Heroicon::OutlinedCheckCircle : null)
            ->iconColor('success')
            ->compact()
            ->schema([
                TextEntry::make('price_'.$plan->getKey())
                    ->label(__('Price'))
                    ->state(self::priceLines($plan, $own ? $subscription : null))
                    ->listWithLineBreaks()
                    ->weight(FontWeight::SemiBold),
                TextEntry::make('ahead_'.$plan->getKey())
                    ->label(__('When you pay ahead'))
                    ->state(self::aheadLines($plan))
                    ->listWithLineBreaks()
                    ->visible(self::aheadLines($plan) !== []),
                TextEntry::make('limits_'.$plan->getKey())
                    ->label(__('Limits'))
                    ->state(self::limitLines($plan))
                    ->listWithLineBreaks()
                    ->placeholder(__('No limits')),
                TextEntry::make('features_'.$plan->getKey())
                    ->label(__('Includes'))
                    ->state(self::named($plan->features()))
                    ->badge()
                    ->color('gray')
                    ->placeholder(__('Only what comes with every plan'))
                    ->visible($own),
                TextEntry::make('adds_'.$plan->getKey())
                    ->label(__('More than your plan'))
                    ->state(self::named($adds))
                    ->badge()
                    ->color('success')
                    ->visible(! $own && $adds !== []),
                TextEntry::make('lacks_'.$plan->getKey())
                    ->label(__('Not in it, but in yours'))
                    ->state(self::named($lacks))
                    ->badge()
                    ->color('danger')
                    ->visible(! $own && $lacks !== []),
            ])
            ->footerActions($own ? [] : [self::askAction($plan, $gym, $request)]);
    }

    private static function askAction(PlatformPlan $plan, Organization $gym, ?PlanRequest $request): Action
    {
        return Action::make('ask')
            ->label(__('Ask for this plan'))
            ->icon(Heroicon::OutlinedHandRaised)
            ->color('primary')
            // Only looking on a support visit (ADR 0048).
            ->visible(fn (): bool => Gate::allows('update', $gym))
            ->disabled($request?->isWaiting() === true)
            ->tooltip($request?->isWaiting() === true ? __('Take your request back first to ask for another plan.') : null)
            ->modalIcon(Heroicon::OutlinedHandRaised)
            ->modalHeading(__('Ask for :plan?', ['plan' => $plan->name]))
            ->modalDescription(__('Nothing changes until the platform accepts it. You are told by SMS.'))
            ->modalSubmitActionLabel(__('Send the request'))
            ->schema([
                TextEntry::make('what_changes')
                    ->label(__('What changes'))
                    ->icon(Heroicon::OutlinedPuzzlePiece)
                    ->state(fn (): array => self::whatChanges($gym, $plan))
                    ->listWithLineBreaks()
                    ->placeholder(__('The gym keeps the features it has.')),
                Textarea::make('note')
                    ->label(__('Note'))
                    ->placeholder(__('We open a second branch in January'))
                    ->helperText(__('Optional. The platform reads it.'))
                    ->maxLength(500),
            ])
            ->action(function (array $data, Action $action) use ($plan, $gym): void {
                Gate::authorize('update', $gym);
                self::orRefuse($action, fn () => PlanRequest::ask(app(CurrentStaff::class)->get(), $plan->refresh(), isset($data['note']) ? (string) $data['note'] : null));

                Notification::make()->success()->title(__('Request sent to the platform.'))->send();
            })
            ->successRedirectUrl(fn (): string => self::getUrl());
    }

    /**
     * What opens and ends for the gym on the plan, and limits it is over.
     *
     * @return list<string>
     */
    private static function whatChanges(Organization $gym, PlatformPlan $plan): array
    {
        $move = PlanMove::of($gym, $plan);
        $lines = $move->opens === [] ? [] : [__('Opens at once: :features', ['features' => implode(', ', self::named($move->opens))])];

        foreach ($move->endings() as $ending) {
            $features = implode(', ', self::named($ending['features']));
            $lines[] = $ending['last_day'] === null
                ? __('Ends at once: :features', ['features' => $features])
                : __('Ends after :date: :features', ['date' => Dates::long($ending['last_day']), 'features' => $features]);
        }

        foreach (Limit::cases() as $limit) {
            $most = $plan->limitOf($limit);
            $now = $most === null ? 0 : app(Packages::class)->countOf($limit, $gym);

            if ($most !== null && $now > $most) {
                $lines[] = $limit->isMonthly()
                    ? __('SMS: you sent :now this month and the plan allows :most. Past that, texts are held until the next month.', ['now' => number_format($now), 'most' => number_format($most)])
                    : __(':what: you have :now and the plan allows :most. You keep them, but can\'t add more.', ['what' => __($limit->label()), 'now' => number_format($now), 'most' => number_format($most)]);
            }
        }

        return $lines;
    }

    private static function stateOf(Feature $feature, Organization $gym): string
    {
        $packages = app(Packages::class);
        $end = $packages->of($gym)->endOf($feature);

        return match (true) {
            $packages->isHidden($feature, $gym) => __('Included, switched off by you'),
            $end !== null => __('Until :date', ['date' => Dates::long($end)]),
            $packages->includes($feature, $gym) => __('Included'),
            $packages->isFinishing($feature, $gym) => __('Not included: finish what is there'),
            default => __('Not included'),
        };
    }

    private static function colorOf(Feature $feature, Organization $gym): string
    {
        $packages = app(Packages::class);

        return match (true) {
            $packages->isHidden($feature, $gym) => 'gray',
            $packages->of($gym)->endOf($feature) !== null => 'warning',
            $packages->includes($feature, $gym) => 'success',
            default => 'gray',
        };
    }

    /**
     * The plan's prices, or the gym's own when it is on the plan.
     *
     * @return list<string>
     */
    private static function priceLines(PlatformPlan $plan, ?GymSubscription $own): array
    {
        $extraBranch = $own === null ? $plan->extra_branch_price : $own->extraBranchPrice();
        $lines = [__(':amount a month', ['amount' => ($own === null ? $plan->monthly_price : $own->monthlyPrice())->format()])];

        if (! $extraBranch->isZero()) {
            $lines[] = __(':amount for each extra branch', ['amount' => $extraBranch->format()]);
        }

        return $lines;
    }

    /**
     * What paying for months at once takes off.
     *
     * @return list<string>
     */
    private static function aheadLines(PlatformPlan $plan): array
    {
        $lines = [];

        foreach (GymCharge::MONTHS as $months) {
            if ($plan->discountFor($months) > 0) {
                $lines[] = __(':months months: :percent% off', ['months' => $months, 'percent' => $plan->discountFor($months)]);
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private static function limitLines(PlatformPlan $plan): array
    {
        $lines = [];

        foreach (Limit::cases() as $limit) {
            $most = $plan->limitOf($limit);

            if ($most !== null) {
                $lines[] = __($limit->shortLabel()).': '.number_format($most);
            }
        }

        return $lines;
    }

    /**
     * @param  array<int, Feature>  $features
     * @return list<string>
     */
    private static function named(array $features): array
    {
        return array_map(fn (Feature $feature): string => __($feature->label()), array_values($features));
    }

    /**
     * @param  callable(): mixed  $change
     */
    private static function orRefuse(Action $action, callable $change): void
    {
        try {
            $change();
        } catch (PlanRequestRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->send();
            $action->halt();
        }
    }

    private static function gym(): Organization
    {
        return app(CurrentOrganization::class)->get();
    }
}
