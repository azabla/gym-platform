<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\PaidHow;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * When and how money of staff pay left the gym (ADR 0080), asked the same way
 * for pay, advances, and tax and pension paid over.
 */
final class PaidHowFields
{
    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        $today = app(CurrentOrganization::class)->get()->today()->toDateString();

        return [
            Grid::make(2)->schema([
                Select::make('method')->label(__('Paid by'))
                    ->required()
                    ->native(false)
                    ->live()
                    ->options(collect(PaymentMethod::forTheDesk())->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => Badges::label($method)])->all()),
                DatePicker::make('paid_on')->hint(Dates::otherCalendarHint())->live()
                    ->label(__('Paid on'))
                    ->required()
                    ->native(false)
                    ->displayFormat('j M Y')
                    ->maxDate($today)
                    ->default($today),
            ]),
            TextInput::make('reference')->label(__('Transaction number'))
                ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                ->prefixIcon(Heroicon::OutlinedHashtag)
                ->maxLength(100)
                ->visible(fn (Get $get): bool => PaymentMethod::tryFrom((string) $get('method'))?->hasReference() ?? false),
        ];
    }

    /**
     * What was filled in.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws PayRefused
     */
    public static function read(array $data): PaidHow
    {
        return PaidHow::of(
            app(CurrentOrganization::class)->get(),
            CarbonImmutable::parse((string) $data['paid_on']),
            PaymentMethod::from((string) $data['method']),
            filled($data['reference'] ?? null) ? (string) $data['reference'] : null,
        );
    }
}
