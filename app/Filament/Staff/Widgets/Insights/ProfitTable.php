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
 * Profit's figures month by month, with what was spent most on (ADR 0047).
 * A branch's profit leaves out what the whole gym spent.
 */
class ProfitTable extends TableWidget
{
    use ReadsInsightFilters;

    protected static ?int $sort = 10;

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::Profit;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Profit, month by month'))
            ->description($this->andTheWholeGym() ? null : __('Expenses for the whole gym are left out of a branch\'s profit.'))
            ->records(fn (): array => array_reverse(array_map(fn (array $month): array => [
                'month' => self::monthLabel($month['month']),
                'taken' => $month['taken'],
                'spent' => $month['spent'],
                'profit' => $month['profit'],
                'top' => self::biggestOf($month['by_category']),
            ], $this->insights()->profit($this->gym(), $this->months(), $this->branchIds(), $this->andTheWholeGym()))))
            ->columns([
                TextColumn::make('month')->label(__('Month'))->weight(FontWeight::SemiBold),
                self::money('taken', __('Taken')),
                self::money('spent', __('Spent')),
                self::money('profit', __('Profit'))->weight(FontWeight::Bold),
                TextColumn::make('top')->label(__('Spent most on'))->color('gray')->placeholder('—'),
            ])
            ->headerActions([DownloadInsightAction::for(self::insight())->chosen(['months' => $this->months()])])
            ->paginated(false);
    }

    /**
     * "Rent (15,000.00 ETB)", the category most was spent on.
     *
     * @param  array<string, Money>  $byCategory
     */
    private static function biggestOf(array $byCategory): ?string
    {
        if ($byCategory === []) {
            return null;
        }

        uasort($byCategory, fn (Money $a, Money $b): int => $b->minor <=> $a->minor);
        $name = (string) array_key_first($byCategory);

        return $name.' ('.$byCategory[$name]->format().')';
    }

    private static function money(string $name, string $label): TextColumn
    {
        return TextColumn::make($name)
            ->label($label)
            ->alignEnd()
            ->fontFamily('mono')
            ->formatStateUsing(fn (mixed $state): string => $state instanceof Money ? $state->format() : '')
            ->color(fn (mixed $state): ?string => $state instanceof Money && $state->isNegative() ? 'danger' : null);
    }
}
