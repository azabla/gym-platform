<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Forms\LeaveKindField;
use App\Filament\Staff\Support\LeaveTexts;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Ask an owner or manager for time off (ADR 0085). Nothing changes until one
 * approves it.
 */
class AskForTimeOffAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'askForTimeOff';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $today = fn (): string => app(CurrentOrganization::class)->get()->today()->toDateString();

        $this->label(__('Ask for time off'))
            ->icon(Heroicon::OutlinedSun)
            ->modalIcon(Heroicon::OutlinedSun)
            ->modalWidth(Width::Large)
            ->modalDescription(__('An owner or manager answers. Your shifts stay as they are until it is approved.'))
            ->modalSubmitActionLabel(__('Ask'))
            ->visible(fn (): bool => Gate::allows('askForLeave', LeaveRequest::class))
            ->schema([
                LeaveKindField::make()->helperText(__('Annual leave comes out of your days for the year. Only days you would have worked count.')),
                Grid::make(2)->schema([
                    DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('From'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->minDate(fn (): string => self::firstDay())
                        ->default($today),
                    DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Until'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->afterOrEqual('starts_on')
                        ->default($today),
                ]),
                TextInput::make('reason')->label(__('Reason'))->maxLength(200)->placeholder(__('Sick, holiday'))
                    ->helperText(__('Only owners and managers see it.')),
                TextEntry::make('what_it_takes')->label(__('What it takes'))
                    ->hiddenLabel()
                    ->listWithLineBreaks()
                    ->color('gray')
                    ->state(fn (Get $get): array => LeaveTexts::whatItTakes(app(CurrentStaff::class)->get(), $get('kind'), $get('starts_on'), $get('ends_on'))),
            ])
            ->action(function (array $data): void {
                Gate::authorize('askForLeave', LeaveRequest::class);

                try {
                    LeaveRequest::ask(app(CurrentStaff::class)->get(), LeaveKindField::chosen($data), CarbonImmutable::parse((string) $data['starts_on']), CarbonImmutable::parse((string) $data['ends_on']), $data['reason'] ?? null);
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($this, $refusal);
                }

                Notification::make()->success()->title(__('Asked. You are told when it is answered.'))->send();
            });
    }

    /**
     * Someone who was sick asks afterwards; a trainer's days start today.
     */
    private static function firstDay(): string
    {
        $today = app(CurrentOrganization::class)->get()->today();

        return (app(CurrentStaff::class)->get()->role === StaffRole::Trainer ? $today : $today->subDays(StaffTimeOff::DAYS_BACK))->toDateString();
    }
}
