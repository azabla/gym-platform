<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Rules\ValidMoneyAmount;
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
 * Give a staff member part of their pay early (ADR 0080), taken back from the
 * months to come. Owners alone give one.
 */
class GiveAdvanceAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'giveAdvance';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Give an advance'))
            ->icon(Heroicon::OutlinedForward)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedForward)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Staff $record): string => __('An advance for :name', ['name' => (string) $record->user?->name]))
            ->modalDescription(fn (Staff $record): string => implode(' ', array_filter([
                __('It is an expense today, and is suggested to be taken back from their pay each month.'),
                SalaryAdvance::leftOf([$record->id])[$record->id]->isZero() ? null : __('They still have :left to give back.', ['left' => SalaryAdvance::leftOf([$record->id])[$record->id]->format()]),
            ])))
            ->visible(fn (Staff $record): bool => ! $record->trashed() && Gate::allows('approvePay', MonthPay::class) && app(Packages::class)->includes(Feature::StaffPay))
            ->schema(fn (): array => [
                Grid::make(2)->schema([
                    TextInput::make('amount')->label(__('Amount'))
                        ->required()
                        ->prefix('ETB')
                        ->placeholder('3,000')
                        ->live(onBlur: true)
                        ->rules(fn (): array => [new ValidMoneyAmount]),
                    TextInput::make('months')->label(__('Taken back over'))
                        ->required()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(SalaryAdvance::MOST_MONTHS)
                        ->default(1)
                        ->suffix(__('months'))
                        ->live(onBlur: true),
                ]),
                TextEntry::make('each_month')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->visible(fn (Get $get): bool => self::eachMonth($get('amount'), $get('months')) !== null)
                    ->state(fn (Get $get): string => __('About :amount a month.', ['amount' => (string) self::eachMonth($get('amount'), $get('months'))])),
                ...PaidHowFields::fields(),
                TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('School fees')),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    $advance = SalaryAdvance::give($record, Money::of((string) $data['amount']), (int) $data['months'], PaidHowFields::read($data), app(CurrentStaff::class)->get(), $data['note'] ?? null);
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Advance of :amount given to :name.', ['amount' => $advance->amount->format(), 'name' => (string) $record->user?->name]))->send();
            });
    }

    private static function eachMonth(mixed $amount, mixed $months): ?string
    {
        if (! is_scalar($amount) || ! is_numeric($months) || (int) $months < 1 || (int) $months > SalaryAdvance::MOST_MONTHS) {
            return null;
        }

        try {
            return Money::of((string) $amount)->share(1, (int) $months)->format();
        } catch (InvalidMoneyAmount) {
            return null;
        }
    }
}
