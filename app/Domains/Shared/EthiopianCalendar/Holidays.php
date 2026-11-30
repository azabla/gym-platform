<?php

declare(strict_types=1);

namespace App\Domains\Shared\EthiopianCalendar;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The public holidays between two days (ADR 0051), worked out where they
 * can be: Enkutatash, Meskel and Timket on their Ethiopian dates, Genna,
 * Adwa, Labour Day, Patriots' Victory and the Downfall of the Derg on their
 * Gregorian ones, Fasika by the Orthodox (Julian) Easter rule with Siklet
 * two days before. The Islamic holidays come in as announced.
 */
final class Holidays
{
    /** [holiday, Ethiopian month, day] */
    private const ON_ETHIOPIAN_DATES = [
        [PublicHoliday::Enkutatash, 1, 1],
        [PublicHoliday::Meskel, 1, 17],
        [PublicHoliday::Timket, 5, 11],
    ];

    /** [holiday, Gregorian month, day] */
    private const ON_GREGORIAN_DATES = [
        [PublicHoliday::Genna, 1, 7],
        [PublicHoliday::Adwa, 3, 2],
        [PublicHoliday::LabourDay, 5, 1],
        [PublicHoliday::PatriotsVictory, 5, 5],
        [PublicHoliday::DergDownfall, 5, 28],
    ];

    /**
     * The holidays from the first day to the last, both "YYYY-MM-DD" and
     * both included, by date.
     *
     * @param  list<Holiday>  $announced  the Islamic holidays' announced dates
     * @return list<Holiday>
     */
    public static function between(string $from, string $to, array $announced = []): array
    {
        $holidays = [];
        $firstYear = (int) substr($from, 0, 4);
        $lastYear = (int) substr($to, 0, 4);

        for ($year = $firstYear; $year <= $lastYear; $year++) {
            foreach (self::ON_GREGORIAN_DATES as [$holiday, $month, $day]) {
                $holidays[] = new Holiday($holiday, sprintf('%04d-%02d-%02d', $year, $month, $day));
            }

            $fasika = self::fasika($year);
            $holidays[] = new Holiday(PublicHoliday::Fasika, $fasika);
            $holidays[] = new Holiday(PublicHoliday::Siklet, self::addDays($fasika, -2));
        }

        // An Ethiopian year starts in September, so the one before the first Gregorian year counts too.
        for ($year = $firstYear - 8; $year <= $lastYear - 7; $year++) {
            foreach (self::ON_ETHIOPIAN_DATES as [$holiday, $month, $day]) {
                $holidays[] = new Holiday($holiday, EthiopianDate::of($year, $month, $day)->toGregorian());
            }
        }

        foreach ($announced as $holiday) {
            $holidays[] = $holiday;
        }

        $within = array_values(array_filter($holidays, fn (Holiday $holiday): bool => $holiday->date >= $from && $holiday->date <= $to));
        usort($within, fn (Holiday $a, Holiday $b): int => [$a->date, $a->holiday->value] <=> [$b->date, $b->holiday->value]);

        return $within;
    }

    /**
     * Fasika, Orthodox Easter Sunday, as a Gregorian date: the Julian
     * calendar's Easter, moved by the 13 days between the calendars from
     * 1900 to 2099.
     */
    public static function fasika(int $year): string
    {
        $a = $year % 4;
        $b = $year % 7;
        $c = $year % 19;
        $d = (19 * $c + 15) % 30;
        $e = (2 * $a + 4 * $b - $d + 34) % 7;
        $month = intdiv($d + $e + 114, 31);
        $day = ($d + $e + 114) % 31 + 1;

        return self::addDays(sprintf('%04d-%02d-%02d', $year, $month, $day), 13);
    }

    private static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify("{$days} days")->format('Y-m-d');
    }
}
