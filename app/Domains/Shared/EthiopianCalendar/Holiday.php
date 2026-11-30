<?php

declare(strict_types=1);

namespace App\Domains\Shared\EthiopianCalendar;

/**
 * A public holiday on a day: which one, and its Gregorian date as
 * "YYYY-MM-DD" (ADR 0051).
 */
final readonly class Holiday
{
    public function __construct(
        public PublicHoliday $holiday,
        public string $date,
    ) {}

    public function ethiopianDate(): EthiopianDate
    {
        return EthiopianDate::fromGregorian($this->date);
    }
}
