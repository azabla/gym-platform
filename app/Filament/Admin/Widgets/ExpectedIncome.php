<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Dashboards\PlatformIncome;
use App\Domains\Shared\Money\Money;
use App\Filament\Admin\Support\ForFullAdmins;
use App\Filament\Staff\Support\Tables;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * What a month is expected to bring, by plan and from extras (ADR 0083).
 */
class ExpectedIncome extends TableWidget
{
    use ForFullAdmins;

    protected static ?int $sort = 3;

    public function table(Table $table): Table
    {
        return $table
            ->heading('Expected each month')
            ->description('If every gym pays, VAT included and with its discount for paying ahead. Gyms on their trial, paused or closed aren\'t counted.')
            ->records(function (): array {
                $expected = app(PlatformIncome::class)->expectedEachMonth();

                return [
                    ...array_map(fn (array $plan): array => ['from' => $plan['plan'], 'gyms' => $plan['gyms'], 'amount' => $plan['amount'], 'is_total' => false], $expected['plans']),
                    ['from' => 'Extras', ...$expected['extras'], 'is_total' => false],
                    ['from' => 'Total', 'gyms' => array_sum(array_column($expected['plans'], 'gyms')), 'amount' => $expected['total'], 'is_total' => true],
                ];
            })
            ->columns([
                TextColumn::make('from')->label('From')->weight(fn (array $record): ?FontWeight => $record['is_total'] ? FontWeight::Bold : null),
                TextColumn::make('gyms')->label('Gyms')->numeric()->alignEnd(),
                Tables::money('amount', fn (array $record): Money => $record['amount'], 'A month'),
            ])
            ->paginated(false);
    }
}
