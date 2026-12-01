<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Insights;

use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\DownloadInsightAction;
use App\Insights\Insight;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * The discounts month by month: in all, by source and by what was sold (ADR 0060).
 */
class DiscountsTable extends TableWidget
{
    use ReadsInsightFilters;

    protected static ?int $sort = 12;

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::Discounts;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Discounts, month by month'))
            ->description(__('Memberships count at the member\'s home branch, training and class passes where they were sold.'))
            ->records(fn (): array => array_reverse(array_map(fn (array $month): array => [
                'month' => self::monthLabel($month['month']),
                'amount' => $month['amount'],
                'sales' => $month['sales'],
                'promo_code' => $month['by_source']['promo_code'],
                'discount_group' => $month['by_source']['discount_group'],
                'typed' => $month['by_source']['typed'],
                'membership' => $month['by_kind']['membership'],
                'training' => $month['by_kind']['training'],
                'class_pass' => $month['by_kind']['class_pass'],
            ], $this->insights()->discounts($this->gym(), $this->months(), $this->branchIds())['months'])))
            ->columns([
                TextColumn::make('month')->label(__('Month'))->weight(FontWeight::SemiBold),
                self::money('amount', __('Given'))->weight(FontWeight::Bold),
                TextColumn::make('sales')->label(__('Sales'))->alignEnd()->numeric(),
                self::money('promo_code', __('Promo codes')),
                self::money('discount_group', __('Discount groups')),
                self::money('typed', __('Typed at the desk')),
                self::money('membership', __('Memberships'))->toggleable(isToggledHiddenByDefault: true),
                self::money('training', __('Training'))->toggleable(isToggledHiddenByDefault: true),
                self::money('class_pass', __('Class passes'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([DownloadInsightAction::for(self::insight())->chosen(['months' => $this->months()])])
            ->paginated(false);
    }

    private static function money(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->alignEnd()
            ->fontFamily('mono')
            ->formatStateUsing(fn (mixed $state): string => $state instanceof Money ? $state->format() : '')
            ->color(fn (mixed $state): ?string => $state instanceof Money && $state->isZero() ? 'gray' : null);
    }
}
