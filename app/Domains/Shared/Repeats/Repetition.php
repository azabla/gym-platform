<?php

declare(strict_types=1);

namespace App\Domains\Shared\Repeats;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * When something repeats (ADR 0066): every month on a day from 1 to 28, so
 * it comes every month, or every week on a weekday (1 is Monday), at a time
 * of day where the gym is, from its first day until its last, if any.
 */
final readonly class Repetition
{
    public const MONTHLY = 'monthly';

    public const WEEKLY = 'weekly';

    public function __construct(
        public string $frequency,
        public int $day,
        public string $time,
        public string $timezone,
        public string $startsOn,
        public ?string $endsOn = null,
    ) {
        if (! in_array($frequency, [self::MONTHLY, self::WEEKLY], true)) {
            throw new InvalidArgumentException("Repeat monthly or weekly, not {$frequency}.");
        }

        [$first, $last] = $frequency === self::MONTHLY ? [1, 28] : [1, 7];

        if ($day < $first || $day > $last) {
            throw new InvalidArgumentException("A {$frequency} repeat's day is from {$first} to {$last}.");
        }

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            throw new InvalidArgumentException("Not a time of day: {$time}.");
        }

        foreach ([$startsOn, $endsOn] as $date) {
            if ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                throw new InvalidArgumentException("Not a day: {$date}.");
            }
        }

        if ($endsOn !== null && $endsOn < $startsOn) {
            throw new InvalidArgumentException('A repeat can\'t end before it starts.');
        }
    }

    /**
     * The first time it comes after the moment, in UTC, or null when that
     * would be after its last day.
     */
    public function nextAfter(CarbonImmutable $moment): ?CarbonImmutable
    {
        $local = $moment->setTimezone($this->timezone);
        $from = CarbonImmutable::parse(max($this->startsOn, $local->toDateString()), $this->timezone);
        [$hour, $minute] = array_map('intval', explode(':', $this->time));

        $next = $this->frequency === self::MONTHLY
            ? $from->setDay($this->day)->setTime($hour, $minute)
            : $from->addDays(($this->day - $from->dayOfWeekIso + 7) % 7)->setTime($hour, $minute);

        if ($next->lessThan($from->startOfDay()) || $next->lessThanOrEqualTo($moment)) {
            $next = $this->frequency === self::MONTHLY
                ? $from->startOfMonth()->addMonthNoOverflow()->setDay($this->day)->setTime($hour, $minute)
                : $next->addWeek();
        }

        if ($next->lessThanOrEqualTo($moment)) {
            $next = $this->frequency === self::MONTHLY ? $next->addMonthNoOverflow() : $next->addWeek();
        }

        return $this->endsOn !== null && $next->toDateString() > $this->endsOn ? null : $next->utc();
    }

    /**
     * As it is stored.
     *
     * @return array{frequency: string, day: int, time: string, starts_on: string, ends_on: string|null}
     */
    public function toArray(): array
    {
        return [
            'frequency' => $this->frequency,
            'day' => $this->day,
            'time' => $this->time,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
        ];
    }
}
