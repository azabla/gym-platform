<?php

declare(strict_types=1);

namespace App\Domains\Training\Enums;

/**
 * Where a training session stands (ADR 0052). Done and no-show use up one of
 * the pack's sessions; requested and booked hold one until they happen or
 * are cancelled or declined.
 */
enum TrainingSessionStatus: string
{
    case Requested = 'requested';
    case Booked = 'booked';
    case Done = 'done';
    case NoShow = 'no_show';
    case Cancelled = 'cancelled';
    case Declined = 'declined';

    /**
     * Whether the session used up one of the pack's sessions.
     */
    public function usesASession(): bool
    {
        return in_array($this, [self::Done, self::NoShow], true);
    }

    /**
     * Whether the session still holds one of the pack's sessions, to happen.
     */
    public function holdsASession(): bool
    {
        return in_array($this, [self::Requested, self::Booked], true);
    }

    /**
     * @return list<string>
     */
    public static function using(): array
    {
        return [self::Done->value, self::NoShow->value];
    }

    /**
     * @return list<string>
     */
    public static function holding(): array
    {
        return [self::Requested->value, self::Booked->value];
    }
}
