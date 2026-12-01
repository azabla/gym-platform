<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets\Insights;

use App\Filament\Staff\Support\TranslatesItsHeading;
use App\Insights\Insight;
use App\Insights\OfferResults;
use Filament\Widgets\ChartWidget;

/**
 * Money taken against discount given for the offers and codes that took the
 * most (ADR 0064).
 */
class OfferResultsChart extends ChartWidget
{
    use ReadsInsightFilters;
    use TranslatesItsHeading;

    /** How many offers and codes the chart shows. */
    private const SHOWN = 8;

    protected static ?int $sort = 14;

    protected ?string $heading = 'Offers and codes';

    protected ?string $description = 'Money taken on the sales made with each, against what came off.';

    protected ?string $maxHeight = '300px';

    protected int|string|array $columnSpan = 'full';

    protected static function insight(): Insight
    {
        return Insight::OfferResults;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $offers = app(OfferResults::class)->of($this->gym(), $this->months(), $this->branchIds());
        usort($offers, fn (array $a, array $b): int => $b['taken']->minor <=> $a['taken']->minor);
        $offers = array_slice($offers, 0, self::SHOWN);

        return [
            'datasets' => [
                ['label' => __('Taken so far'), 'data' => array_map(fn (array $offer): float => (float) $offer['taken']->toDecimal(), $offers), 'backgroundColor' => '#10b981'],
                ['label' => __('Discount given'), 'data' => array_map(fn (array $offer): float => (float) $offer['discount']->toDecimal(), $offers), 'backgroundColor' => '#f59e0b'],
            ],
            'labels' => array_map(fn (array $offer): string => self::nameOf($offer['name']), $offers),
        ];
    }

    /**
     * The row's name, in the reader's language for the one-member row.
     */
    private static function nameOf(string $name): string
    {
        return $name === OfferResults::ONE_MEMBER ? __(OfferResults::ONE_MEMBER) : $name;
    }
}
