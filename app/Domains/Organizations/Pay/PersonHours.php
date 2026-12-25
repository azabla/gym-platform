<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Pay;

/**
 * One person's hours over some days, in minutes: all their shifts on the
 * rota, those still to come and those off for time off included; the time
 * they were in, and the part of it for no shift; and what was missed of the
 * shifts that are over.
 */
final readonly class PersonHours
{
    public function __construct(
        public int $rotaMinutes = 0,
        public int $workedMinutes = 0,
        public int $extraMinutes = 0,
        public int $missedShifts = 0,
        public int $missedMinutes = 0,
        public int $timesLateOrEarly = 0,
        public int $lateOrEarlyMinutes = 0,
        public int $toCheck = 0,
    ) {}
}
