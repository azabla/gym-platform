<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Filament\Staff\Support\SwapTexts;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Ask a colleague to take one of one's shifts, or to exchange it, or offer it
 * to everyone who could (ADR 0085).
 */
class SwapShiftAction extends Action
{
    public static function getDefaultName(): string
    {
        return 'swapShift';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Swap'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalIcon(Heroicon::OutlinedArrowsRightLeft)
            ->modalWidth(Width::Large)
            ->modalHeading(__('Swap this shift'))
            ->modalDescription(fn (Shift $record): string => __(':shift. It stays yours until your colleague agrees and an owner or manager approves.', ['shift' => SwapTexts::shift($record, self::timezone())]))
            ->modalSubmitActionLabel(__('Ask'))
            ->visible(fn (Shift $record): bool => ! $record->hasStarted(CarbonImmutable::now()) && Gate::allows('askToSwap', [ShiftSwap::class, $record]))
            ->schema([
                Radio::make('how')->label(__('How'))
                    ->options(self::ways())
                    ->default('take')
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('colleague_staff_id', null);
                        $set('back_shift_id', null);
                    }),
                Select::make('colleague_staff_id')->label(__('Colleague'))
                    ->native(false)
                    ->required()
                    ->live()
                    ->visible(fn (Get $get): bool => $get('how') !== 'everyone')
                    ->options(fn (Shift $record, Get $get): array => self::names(self::isExchange($get)
                        ? ShiftSwap::colleaguesOf($record)
                        : ShiftSwap::whoCouldTake($record, CarbonImmutable::now())))
                    ->afterStateUpdated(fn (Set $set): mixed => $set('back_shift_id', null))
                    ->helperText(fn (Get $get): ?string => self::isExchange($get) ? null : __('Those with the same role at this branch who aren\'t off or working then.')),
                Select::make('back_shift_id')->label(__('For their shift'))
                    ->native(false)
                    ->required()
                    ->visible(fn (Get $get): bool => self::isExchange($get))
                    ->options(fn (Shift $record, Get $get): array => self::exchanges($record, $get('colleague_staff_id')))
                    ->helperText(__('Only shifts you both could work.')),
                TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('I have an exam that morning')),
            ])
            ->action(function (array $data, Shift $record): void {
                Gate::authorize('askToSwap', [ShiftSwap::class, $record]);

                try {
                    $data['how'] === 'everyone'
                        ? ShiftSwap::offer($record, $data['note'] ?? null, CarbonImmutable::now())
                        : ShiftSwap::ask(
                            $record,
                            Staff::query()->findOrFail((int) $data['colleague_staff_id']),
                            $data['how'] === 'exchange' ? Shift::query()->findOrFail((int) $data['back_shift_id']) : null,
                            $data['note'] ?? null,
                            CarbonImmutable::now(),
                        );
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($this, $refusal);
                }

                Notification::make()->success()->title(__('Asked. You are told when it is answered.'))->send();
            });
    }

    /**
     * @return array<string, string>
     */
    private static function ways(): array
    {
        return [
            'take' => __('A colleague takes it'),
            'exchange' => __('Exchange it for one of theirs'),
            'everyone' => __('Offer it to everyone: the first to agree gets it'),
        ];
    }

    private static function isExchange(Get $get): bool
    {
        return $get('how') === 'exchange';
    }

    /**
     * @param  Collection<int, Staff>  $staff
     * @return array<int, string>
     */
    private static function names(Collection $staff): array
    {
        return $staff->mapWithKeys(fn (Staff $one): array => [$one->id => (string) $one->user?->name])->all();
    }

    /**
     * @return array<int, string>
     */
    private static function exchanges(Shift $shift, mixed $colleagueId): array
    {
        $colleague = ShiftSwap::colleaguesOf($shift)->first(fn (Staff $staff): bool => $staff->id === (int) $colleagueId);

        return $colleague === null ? [] : ShiftSwap::exchangesWith($shift, $colleague, CarbonImmutable::now())
            ->mapWithKeys(fn (Shift $back): array => [$back->id => SwapTexts::shift($back, self::timezone())])->all();
    }

    private static function timezone(): string
    {
        return app(CurrentOrganization::class)->get()->timezone;
    }
}
