<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Sheets;

use App\Domains\Organizations\Pay\PersonHours;
use App\Domains\Shared\Money\Money;

/**
 * What one person did in a month (ADR 0080): their hours and the sessions
 * they gave. Kept with the pay when it is approved, so what changes
 * afterwards can be told from what was paid.
 */
final readonly class MonthFacts
{
    public function __construct(
        public PersonHours $hours,
        public int $sessions,
        public Money $sessionsEarned,
    ) {}

    public static function none(): self
    {
        return new self(new PersonHours, 0, Money::zero());
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [...get_object_vars($this->hours), 'sessions' => $this->sessions, 'sessionsEarnedMinor' => $this->sessionsEarned->minor];
    }

    /**
     * @param  array<string, int>  $kept
     */
    public static function fromArray(array $kept): self
    {
        return new self(
            new PersonHours(
                rotaMinutes: $kept['rotaMinutes'] ?? 0,
                workedMinutes: $kept['workedMinutes'] ?? 0,
                extraMinutes: $kept['extraMinutes'] ?? 0,
                missedShifts: $kept['missedShifts'] ?? 0,
                missedMinutes: $kept['missedMinutes'] ?? 0,
                timesLateOrEarly: $kept['timesLateOrEarly'] ?? 0,
                lateOrEarlyMinutes: $kept['lateOrEarlyMinutes'] ?? 0,
                toCheck: $kept['toCheck'] ?? 0,
                unpaidDays: $kept['unpaidDays'] ?? 0,
                unpaidMinutes: $kept['unpaidMinutes'] ?? 0,
            ),
            $kept['sessions'] ?? 0,
            Money::ofMinor($kept['sessionsEarnedMinor'] ?? 0),
        );
    }
}
