<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Standings;

/**
 * What one person's shifts and clock-ins over some days come to (ADR 0079),
 * in minutes: the shifts that are over, the time they were in, the part of it
 * that was for no shift, how often they were late, left early or didn't come,
 * how long the shifts they missed were, and how many clock-outs are still to
 * be checked.
 */
final readonly class HoursWorked
{
    public function __construct(
        public int $shifts = 0,
        public int $plannedMinutes = 0,
        public int $workedMinutes = 0,
        public int $extraMinutes = 0,
        public int $timesLate = 0,
        public int $lateMinutes = 0,
        public int $timesLeftEarly = 0,
        public int $earlyMinutes = 0,
        public int $missed = 0,
        public int $toCheck = 0,
        public int $missedMinutes = 0,
    ) {}
}
