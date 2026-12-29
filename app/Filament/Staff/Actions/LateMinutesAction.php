<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Models\ShiftSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * After how many minutes the gym calls someone late for their shift, or gone
 * early (ADR 0079), set by its owners. Shifts gone by are judged by it too.
 */
class LateMinutesAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'changeLateMinutes';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change'))
            ->modalHeading(__('Change when staff are late'))
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalWidth(Width::Medium)
            ->modalDescription(__('Owners and managers are told once someone is later than this. Shifts gone by are counted anew.'))
            ->visible(fn (): bool => Gate::allows('update', app(CurrentOrganization::class)->get()) && app(Packages::class)->includes(Feature::Shifts))
            ->fillForm(fn (): array => self::settings()->only(['late_after_minutes']))
            ->schema([
                TextInput::make('late_after_minutes')->label(__('Late after'))
                    ->required()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(ShiftSettings::MOST_LATE_AFTER_MINUTES)
                    ->suffix(__('minutes'))
                    ->helperText(__('Leaving early counts the same way.')),
            ])
            ->action(function (array $data): void {
                self::settings()->set((int) $data['late_after_minutes']);

                Notification::make()->success()->title(__('Saved.'))->send();
            });
    }

    private static function settings(): ShiftSettings
    {
        return ShiftSettings::of(app(CurrentOrganization::class)->get());
    }
}
