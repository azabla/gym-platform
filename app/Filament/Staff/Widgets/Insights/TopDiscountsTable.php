<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Insights;

use App\Domains\Shared\Money\Money;
use App\Insights\Insight;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The five promo codes, offers and discount groups that gave the most over
 * the months shown (ADR 0060); an offer's codes count together (ADR 0062).
 */
class TopDiscountsTable extends TableWidget
{
    use ReadsInsightFilters;

    protected static ?int $sort = 13;

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::Discounts;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Codes and groups that gave the most'))
            ->description(__('Over the months shown, most first.'))
            ->records(fn (): array => array_map(fn (array $one): array => [
                'name' => $one['name'],
                'source' => match ($one['source']) {
                    'promo_code' => __('Promo code'),
                    'offer' => __('Offer'),
                    default => __('Discount group'),
                },
                'amount' => $one['amount'],
                'sales' => $one['sales'],
            ], $this->insights()->discounts($this->gym(), $this->months(), $this->branchIds())['top']))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight(FontWeight::SemiBold),
                TextColumn::make('source')->label(__('Source'))->badge()->color('gray'),
                TextColumn::make('amount')->label(__('Given'))
                    ->alignEnd()
                    ->fontFamily('mono')
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof Money ? $state->format() : ''),
                TextColumn::make('sales')->label(__('Sales'))->alignEnd()->numeric(),
            ])
            ->emptyStateHeading(__('No promo code or discount group was used'))
            ->emptyStateIcon('heroicon-o-receipt-percent')
            ->paginated(false);
    }
}
