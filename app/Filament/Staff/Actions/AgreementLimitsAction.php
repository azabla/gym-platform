<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * What receptionists may agree on their own when a member pays in parts
 * (ADR 0077), set by the gym's owners. Agreements already made stay.
 */
class AgreementLimitsAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'changeAgreementLimits';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change'))
            ->modalHeading(__('Change paying in parts'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->modalWidth(Width::Large)
            ->modalDescription(__('How far receptionists may go on their own. Owners and managers can always agree more; it shows in the money log.'))
            ->visible(fn (): bool => Gate::allows('update', app(CurrentOrganization::class)->get()))
            ->fillForm(fn (): array => self::limits()->only(['most_parts', 'most_days']))
            ->schema([
                TextInput::make('most_parts')->label(__('Most parts'))
                    ->required()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(PaymentAgreement::MOST_PARTS)
                    ->helperText(__('0 leaves agreeing parts to owners and managers.')),
                TextInput::make('most_days')->label(__('Most days until the last part'))
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(AgreementLimits::HIGHEST_MOST_DAYS)
                    ->suffix(__('days')),
            ])
            ->action(function (array $data): void {
                self::limits()->set((int) $data['most_parts'], (int) $data['most_days']);

                Notification::make()->success()->title(__('Limits for paying in parts saved.'))->send();
            });
    }

    private static function limits(): AgreementLimits
    {
        return AgreementLimits::of(app(CurrentOrganization::class)->get());
    }
}
