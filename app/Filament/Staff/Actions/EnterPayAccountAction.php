<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\PayAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Enter the bank account a staff member's pay goes to (ADR 0086), their own
 * or that of someone whose pay they prepare. The number is typed twice.
 */
class EnterPayAccountAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'enterPayAccount';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Enter account'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedBuildingLibrary)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Staff $record): string => $record->is(app(CurrentStaff::class)->get()) ? __('The account you are paid to') : __('The account :name is paid to', ['name' => (string) $record->user?->name]))
            ->modalDescription(fn (): string => app(CurrentStaff::class)->get()->role === StaffRole::Owner
                ? __('It is used from now on, instead of the one before.')
                : __('An owner confirms it before pay goes to it. Until then the one before is used.'))
            ->visible(fn (Staff $record): bool => Gate::allows('enterPayAccount', [PayAccount::class, $record]))
            ->fillForm(fn (Staff $record): array => ['holder_name' => $record->user?->name])
            ->schema([
                Select::make('bank')->label(__('Bank'))
                    ->required()
                    ->native(false)
                    ->searchable()
                    ->live()
                    ->options(collect(Bank::cases())->mapWithKeys(fn (Bank $bank): array => [$bank->value => __($bank->label())])->all()),
                TextInput::make('other_bank')->label(__('Name of the bank'))
                    ->required()
                    ->maxLength(60)
                    ->visible(fn (Get $get): bool => $get('bank') === Bank::Other->value),
                TextInput::make('holder_name')->label(__('Name on the account'))
                    ->required()
                    ->maxLength(100)
                    ->helperText(__('As the bank has it, or the transfer may come back.')),
                Grid::make(2)->schema([
                    TextInput::make('number')->label(__('Account number'))
                        ->required()
                        ->maxLength(40)
                        ->placeholder('1000123456789')
                        ->autocomplete(false),
                    TextInput::make('number_again')->label(__('Account number again'))
                        ->required()
                        ->same('number')
                        ->validationMessages(['same' => __('The two numbers aren\'t the same.')])
                        ->autocomplete(false),
                ]),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                Gate::authorize('enterPayAccount', [PayAccount::class, $record]);
                $by = app(CurrentStaff::class)->get();

                try {
                    PayAccount::enter($record, Bank::from((string) $data['bank']), $data['other_bank'] ?? null, (string) $data['holder_name'], (string) $data['number'], $by);
                } catch (PayRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title($by->role === StaffRole::Owner ? __('Saved.') : __('Saved. It waits for an owner to confirm it.'))->send();
            });
    }
}
