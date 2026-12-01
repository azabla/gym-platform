<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Insights;

use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\DownloadInsightAction;
use App\Filament\Staff\Support\Dates;
use App\Insights\Insight;
use App\Insights\OfferResults;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Each offer and promo code made in the months shown, newest first: codes
 * given and used, sales, what came off, what they cost and the money taken
 * on them so far (ADR 0064).
 */
class OfferResultsTable extends TableWidget
{
    use ReadsInsightFilters;

    protected static ?int $sort = 15;

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::OfferResults;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('How each offer and code did'))
            ->description(__('Offers and codes made in the months shown, with all their sales so far. Taken grows as members pay what they owe.'))
            ->records(fn (): array => array_map(fn (array $offer): array => [
                'name' => $offer['name'] === OfferResults::ONE_MEMBER ? __(OfferResults::ONE_MEMBER) : $offer['name'],
                'kind' => match ($offer['kind']) {
                    'offer' => __('Offer'),
                    'one_member' => __('For one member'),
                    default => __('Promo code'),
                },
                'made_on' => Dates::short($offer['made_on']),
                'uptake' => $offer['given'] === null
                    ? trans_choice('{0} Not used|{1} Used once|[2,*] Used :count times', $offer['used'])
                    : __(':used of :given used (:percent%)', ['used' => $offer['codes_used'], 'given' => $offer['given'], 'percent' => $offer['given'] === 0 ? 0 : (int) round(100 * $offer['codes_used'] / $offer['given'])]),
                'discount' => $offer['discount'],
                'sold_for' => $offer['sold_for'],
                'taken' => $offer['taken'],
            ], $this->offers()))
            ->columns([
                TextColumn::make('name')->label(__('Offer or code'))->weight(FontWeight::SemiBold),
                TextColumn::make('kind')->label(__('Kind'))->badge()->color('gray'),
                TextColumn::make('made_on')->label(__('Made on'))->color('gray'),
                TextColumn::make('uptake')->label(__('Used')),
                self::money('discount', __('Discount given')),
                self::money('sold_for', __('Sold for'))->toggleable(),
                self::money('taken', __('Taken so far'))->weight(FontWeight::Bold),
            ])
            ->emptyStateHeading(__('No offers or promo codes made in these months'))
            ->emptyStateIcon('heroicon-o-gift')
            ->headerActions([DownloadInsightAction::for(self::insight())->chosen(['months' => $this->months()])])
            ->paginated(false);
    }

    /**
     * @return list<array{kind: string, name: string, made_on: string, given: int|null, codes_used: int, used: int, discount: Money, sold_for: Money, taken: Money}>
     */
    private function offers(): array
    {
        return app(OfferResults::class)->of($this->gym(), $this->months(), $this->branchIds());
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
