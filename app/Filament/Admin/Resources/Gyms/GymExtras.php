<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Gyms;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\Shared\Money\Money;
use App\Filament\Admin\Support\AdminAccess;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * What the platform gives one gym on top of its plan, on the gym's page
 * (ADR 0083): the list, for every admin, and giving, extending and ending
 * one, for full admins.
 */
final class GymExtras
{
    public static function section(): Section
    {
        return Section::make('Extras')
            ->key('extras')
            ->description('On top of its plan: a feature the plan lacks, or room for more members, branches, staff or SMS a month.')
            ->icon(Heroicon::OutlinedGift)
            ->schema([
                TextEntry::make('extras')
                    ->hiddenLabel()
                    ->state(fn (Organization $record): array => array_map(self::line(...), GymExtra::runningAt($record)))
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->placeholder(fn (Organization $record): string => GymSubscription::of($record) === null
                        ? 'None: it isn\'t billed, so it has everything.'
                        : 'None: it has what its plan includes.'),
            ])
            ->headerActions([
                self::giveAction(),
                self::extendAction(),
                self::endAction(),
            ]);
    }

    private static function giveAction(): Action
    {
        return Action::make('giveExtra')
            ->label('Give an extra')
            ->icon(Heroicon::OutlinedGift)
            ->authorize(AdminAccess::isFull(...))
            ->visible(fn (Organization $record): bool => ! $record->isClosed() && self::whatItLacks($record) !== [])
            ->modalIcon(Heroicon::OutlinedGift)
            ->modalHeading(fn (Organization $record): string => 'Give '.$record->name.' an extra')
            ->modalDescription('It opens at once, and its owners are told by SMS. When it ends, what is open can still be finished and nothing is deleted.')
            ->modalSubmitActionLabel('Give the extra')
            ->schema([
                Select::make('what')
                    ->options(fn (Organization $record): array => self::whatItLacks($record))
                    ->native(false)
                    ->required()
                    ->live(),
                TextInput::make('how_many')
                    ->label('How many more')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(100_000)
                    ->placeholder('50')
                    ->visible(fn (Get $get): bool => self::limitIn($get('what')) !== null)
                    ->required(fn (Get $get): bool => self::limitIn($get('what')) !== null),
                self::lastsField(),
                self::endsOnField(),
                Radio::make('price')
                    ->options(['free' => 'Free', 'monthly' => 'A price a month'])
                    ->default('free')
                    ->inline()
                    ->live()
                    ->required(),
                TextInput::make('monthly_price')
                    ->label('Price a month')
                    ->prefix('ETB')
                    ->placeholder('300')
                    ->rules([new ValidMoneyAmount])
                    ->helperText('VAT included. The discount for paying several months at once isn\'t taken off it.')
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => $get('price') === 'monthly')
                    ->required(fn (Get $get): bool => $get('price') === 'monthly'),
                TextEntry::make('charged')
                    ->label('How it is charged')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('gray')
                    ->visible(fn (Get $get): bool => $get('price') === 'monthly')
                    ->state(fn (Organization $record, Get $get): string => self::howItIsCharged($record, $get)),
                self::reasonField('Opening promised them until their second branch is ready'),
            ])
            ->action(function (Organization $record, array $data, Action $action): void {
                $endsOn = $data['lasts'] === 'date' ? CarbonImmutable::parse((string) $data['ends_on']) : null;
                $price = $data['price'] === 'monthly' ? Money::of((string) $data['monthly_price']) : null;
                $limit = self::limitIn($data['what']);
                $terms = $limit === null
                    ? ExtraTerms::feature(Feature::from(substr((string) $data['what'], strlen('feature:'))), $endsOn, $price)
                    : ExtraTerms::more($limit, (int) $data['how_many'], $endsOn, $price);

                self::orRefuse($action, fn () => GymExtra::give($record, $terms, (string) $data['reason'], AdminAccess::admin()));

                Notification::make()->success()->title('Extra given. The owners are told.')->send();
            });
    }

    private static function extendAction(): Action
    {
        return Action::make('extendExtra')
            ->label('Extend')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->authorize(AdminAccess::isFull(...))
            ->visible(fn (Organization $record): bool => self::optionsOf($record, onlyWithAnEnd: true) !== [])
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->modalHeading('Let an extra last longer')
            ->modalSubmitActionLabel('Extend')
            ->schema([
                self::whichField(onlyWithAnEnd: true),
                self::lastsField(),
                self::endsOnField(),
            ])
            ->action(function (Organization $record, array $data, Action $action): void {
                $until = $data['lasts'] === 'date' ? CarbonImmutable::parse((string) $data['ends_on']) : null;
                self::orRefuse($action, fn () => self::extraOf($record, $data)->extend($until, AdminAccess::admin()));

                Notification::make()->success()->title('Extra extended.')->send();
            });
    }

    private static function endAction(): Action
    {
        return Action::make('endExtra')
            ->label('End')
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->authorize(AdminAccess::isFull(...))
            ->visible(fn (Organization $record): bool => self::optionsOf($record) !== [])
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->modalHeading('End an extra now')
            ->modalDescription('Its owners are told. What is open can still be finished, and nothing is deleted.')
            ->modalSubmitActionLabel('End the extra')
            ->schema([
                self::whichField(),
                TextEntry::make('when')
                    ->label('When it ends')
                    ->icon(Heroicon::OutlinedClock)
                    ->color('gray')
                    ->state(function (Organization $record, Get $get): string {
                        $extra = is_numeric($get('extra')) ? self::find($record, (int) $get('extra')) : null;
                        $lastDay = $extra?->lastDayIfEndedNow($record->today());

                        return match (true) {
                            $lastDay === null => 'Choose an extra.',
                            $lastDay->lessThan($record->today()) => 'At once.',
                            default => 'After '.$lastDay->format('j M Y').', the last day it was invoiced for.',
                        };
                    }),
                self::reasonField('They moved to a bigger plan instead'),
            ])
            ->action(function (Organization $record, array $data, Action $action): void {
                self::orRefuse($action, fn () => self::extraOf($record, $data)->end((string) $data['reason'], AdminAccess::admin()));

                Notification::make()->success()->title('Extra ended. The owners are told.')->send();
            });
    }

    /**
     * "Members: 50 more, until 31 Jan 2027 · 300.00 ETB a month · Why: …";
     * the price and the reason only for full admins.
     */
    private static function line(GymExtra $extra): string
    {
        $line = $extra->name().', '.($extra->ends_on === null ? 'no end' : 'until '.$extra->ends_on->format('j M Y'));
        $plan = GymSubscription::query()->acrossOrganizations()->where('organization_id', $extra->organization_id)->with('plan')->first()?->plan;

        if (AdminAccess::isFull()) {
            $line .= ' · '.($extra->isFree() ? 'free' : $extra->monthly_price->format().' a month').' · Why: '.$extra->reason;
        }

        return $line.($plan !== null && $extra->isInPlan($plan) ? ' · in its plan by now, so not charged' : '');
    }

    /**
     * What an extra may be: features its plan lacks, and what its plan limits.
     *
     * @return array<string, array<string, string>>
     */
    private static function whatItLacks(Organization $gym): array
    {
        $plan = GymSubscription::of($gym)?->plan;

        if ($plan === null) {
            return [];
        }

        $given = array_map(fn (GymExtra $extra): ?Feature => $extra->feature, GymExtra::runningAt($gym));
        $options = [];

        foreach (Feature::cases() as $feature) {
            if (! in_array($feature, [...$plan->features(), ...$given], true)) {
                $options['A feature its plan lacks']['feature:'.$feature->value] = $feature->label();
            }
        }

        foreach (Limit::cases() as $limit) {
            if ($plan->limitOf($limit) !== null) {
                $options['Room for more']['limit:'.$limit->value] = sprintf('More %s (its plan allows %s)', $limit->isMonthly() ? $limit->shortLabel() : lcfirst($limit->shortLabel()), number_format((int) $plan->limitOf($limit)));
            }
        }

        return $options;
    }

    private static function limitIn(mixed $what): ?Limit
    {
        return is_string($what) && str_starts_with($what, 'limit:') ? Limit::tryFrom(substr($what, strlen('limit:'))) : null;
    }

    private static function howItIsCharged(Organization $gym, Get $get): string
    {
        $from = GymSubscription::of($gym)?->next_period_starts_on->max($gym->today());
        $endsOn = $get('lasts') === 'date' && filled($get('ends_on')) ? CarbonImmutable::parse((string) $get('ends_on')) : null;

        if ($from === null) {
            return '';
        }

        return $endsOn !== null && $endsOn->lessThan($from)
            ? 'It ends before the next period to invoice, from '.$from->format('j M Y').', so it is never charged.'
            : 'On a line of its own from the next invoice, for the period from '.$from->format('j M Y').', for each month that starts while it runs. Until then it is free.';
    }

    private static function lastsField(): Radio
    {
        return Radio::make('lasts')
            ->label('How long')
            ->options(['date' => 'Until a day', 'no_end' => 'No end: until you end it'])
            ->default('date')
            ->inline()
            ->live()
            ->required();
    }

    private static function endsOnField(): DatePicker
    {
        return DatePicker::make('ends_on')
            ->label('Last day')
            ->native(false)
            ->displayFormat('j M Y')
            ->minDate(fn (Organization $record): string => $record->today()->toDateString())
            ->live()
            ->visible(fn (Get $get): bool => $get('lasts') === 'date')
            ->required(fn (Get $get): bool => $get('lasts') === 'date');
    }

    private static function reasonField(string $example): Textarea
    {
        return Textarea::make('reason')
            ->label('Why')
            ->placeholder($example)
            ->helperText('For the admin log. The owners don\'t read this.')
            ->required()
            ->maxLength(500);
    }

    private static function whichField(bool $onlyWithAnEnd = false): Select
    {
        return Select::make('extra')
            ->label('Which')
            ->options(fn (Organization $record): array => self::optionsOf($record, $onlyWithAnEnd))
            ->default(fn (Organization $record): ?int => array_key_first(self::optionsOf($record, $onlyWithAnEnd)))
            ->selectablePlaceholder(false)
            ->native(false)
            ->required()
            ->live();
    }

    /**
     * @return array<int, string>
     */
    private static function optionsOf(Organization $gym, bool $onlyWithAnEnd = false): array
    {
        $options = [];

        foreach (GymExtra::runningAt($gym) as $extra) {
            if (! $onlyWithAnEnd || $extra->ends_on !== null) {
                $options[$extra->id] = $extra->name().', '.($extra->ends_on === null ? 'no end' : 'until '.$extra->ends_on->format('j M Y'));
            }
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function extraOf(Organization $gym, array $data): GymExtra
    {
        return self::find($gym, (int) $data['extra']) ?? throw BillingRefused::extraEnded();
    }

    private static function find(Organization $gym, int $id): ?GymExtra
    {
        return GymExtra::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->find($id);
    }

    /**
     * @param  callable(): mixed  $change
     */
    private static function orRefuse(Action $action, callable $change): void
    {
        try {
            $change();
        } catch (BillingRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->send();
            $action->halt();
        }
    }
}
