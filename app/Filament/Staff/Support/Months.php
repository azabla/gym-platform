<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use Carbon\CarbonImmutable;

/**
 * The months staff choose from on a page that shows one at a time: this
 * month and the eleven before it.
 */
final class Months
{
    /**
     * Newest first, as "2026-11" => "Nov 2026".
     *
     * @return array<string, string>
     */
    public static function options(CarbonImmutable $today): array
    {
        $options = [];

        for ($i = 0; $i < 12; $i++) {
            $month = $today->startOfMonth()->subMonths($i);
            $options[$month->format('Y-m')] = Dates::month($month);
        }

        return $options;
    }

    /**
     * The first day of the month chosen, or of this month when it isn't one
     * of those offered.
     */
    public static function chosen(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        return is_string($value) && isset(self::options($today)[$value]) ? CarbonImmutable::parse("{$value}-01") : $today->startOfMonth();
    }
}
