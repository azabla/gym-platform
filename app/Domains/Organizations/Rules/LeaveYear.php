<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Shared\EthiopianCalendar\EthiopianDate;
use Carbon\CarbonImmutable;

/**
 * The day a gym's leave year starts (ADR 0085), when everyone's annual leave
 * is counted afresh.
 */
enum LeaveYear: string
{
    case January = 'january';
    case Meskerem = 'meskerem';
    case Hamle = 'hamle';

    public function label(): string
    {
        return match ($this) {
            self::January => '1 January',
            self::Meskerem => 'Ethiopian New Year (1 Meskerem)',
            self::Hamle => '1 Hamle (8 July)',
        };
    }

    /**
     * The first and last day of the leave year the day falls in.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function around(CarbonImmutable $day): array
    {
        $start = $this->startIn($day->year);
        $start = $start->toDateString() > $day->toDateString() ? $this->startIn($day->year - 1) : $start;

        return [$start, $this->startIn($start->year + 1)->subDay()];
    }

    /**
     * The day it starts in a Gregorian year.
     */
    private function startIn(int $year): CarbonImmutable
    {
        return CarbonImmutable::parse(match ($this) {
            self::January => sprintf('%04d-01-01', $year),
            // Meskerem and Hamle of the Ethiopian years 7 and 8 behind.
            self::Meskerem => EthiopianDate::of($year - 7, 1, 1)->toGregorian(),
            self::Hamle => EthiopianDate::of($year - 8, 11, 1)->toGregorian(),
        });
    }
}
