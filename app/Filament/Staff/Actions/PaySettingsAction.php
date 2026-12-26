<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Statutory\Pension;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * How the gym works out pay (ADR 0080), set by its owners: whether income tax
 * and pension are taken, and what an extra hour is worth.
 */
class PaySettingsAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'changePaySettings';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change pay settings'))
            ->icon(Heroicon::OutlinedCog6Tooth)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedCog6Tooth)
            ->modalWidth(Width::Large)
            ->modalDescription(__('Counts for every month that isn\'t approved yet. It shows in the money log.'))
            ->visible(fn (): bool => Gate::allows('changePaySettings', MonthPay::class))
            ->fillForm(fn (): array => self::settings()->only(['takes_tax', 'takes_pension', 'extra_hours_percent']))
            ->schema(fn (): array => [
                Callout::make(__('Ask your accountant first'))
                    ->description(__('Have an accountant confirm the rates and what they are taken from before you turn either on. Then turn them on for each person in Set pay.'))
                    ->warning(),
                Toggle::make('takes_tax')->label(__('Take income tax'))
                    ->helperText(__('By the government\'s bands, on all taxed pay, before the pension is taken off.')),
                Toggle::make('takes_pension')->label(__('Take pension'))
                    ->helperText(__(':person% from the person and :gym% from the gym, on their salary or hours. Extra hours, sessions and additions don\'t count.', Pension::percentages(app(CurrentOrganization::class)->get()->today()->startOfMonth()))),
                TextInput::make('extra_hours_percent')->label(__('An extra hour is paid at'))
                    ->required()
                    ->integer()
                    ->minValue(PaySettings::LEAST_EXTRA_HOURS_PERCENT)
                    ->maxValue(PaySettings::MOST_EXTRA_HOURS_PERCENT)
                    ->suffix('%')
                    ->helperText(__('Of an ordinary hour, for people on a monthly salary. 150% is one and a half times.')),
            ])
            ->action(function (array $data): void {
                self::settings()->set((bool) $data['takes_tax'], (bool) $data['takes_pension'], (int) $data['extra_hours_percent']);

                Notification::make()->success()->title(__('Saved.'))->send();
            });
    }

    private static function settings(): PaySettings
    {
        return PaySettings::of(app(CurrentOrganization::class)->get());
    }
}
