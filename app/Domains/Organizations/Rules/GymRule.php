<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

/**
 * A number a gym's owners may set for the whole gym (ADR 0082), by its column
 * in gym_rules: what it is, what is allowed, and how it reads. The settings
 * page, the staff API and the log all ask here. What every gym starts with is
 * in GymRules.
 */
enum GymRule: string
{
    case ClassCancelHours = 'class_cancel_hours';
    case SessionCancelHours = 'session_cancel_hours';
    case ClassReminderHours = 'class_reminder_hours';
    case SessionReminderHours = 'session_reminder_hours';
    case CheckInAgainMinutes = 'check_in_again_minutes';
    case InsideMinutes = 'inside_minutes';

    public function label(): string
    {
        return match ($this) {
            self::ClassCancelHours => 'Members cancel a class in the app until',
            self::SessionCancelHours => 'Members cancel a training session in the app until',
            self::ClassReminderHours => 'Reminder of a class',
            self::SessionReminderHours => 'Reminder of a training session',
            self::CheckInAgainMinutes => 'The same member can check in again after',
            self::InsideMinutes => 'Counted as inside after checking in for',
        };
    }

    public function least(): int
    {
        return match ($this) {
            self::ClassCancelHours, self::SessionCancelHours, self::CheckInAgainMinutes => 0,
            self::ClassReminderHours, self::SessionReminderHours => 1,
            self::InsideMinutes => 15,
        };
    }

    public function most(): int
    {
        return match ($this) {
            self::ClassCancelHours, self::SessionCancelHours => 72,
            self::ClassReminderHours, self::SessionReminderHours => 48,
            self::CheckInAgainMinutes => 240,
            self::InsideMinutes => 480,
        };
    }

    /**
     * Whether it can be turned off, kept as null.
     */
    public function canBeOff(): bool
    {
        return in_array($this, [self::ClassReminderHours, self::SessionReminderHours], true);
    }

    /**
     * Why it can't be set to the value, or null when it can.
     */
    public function problemWith(mixed $value): ?string
    {
        if ($value === null) {
            return $this->canBeOff() ? null : __('This can\'t be turned off.');
        }

        return is_int($value) && $value >= $this->least() && $value <= $this->most()
            ? null
            : __('Choose a whole number from :least to :most.', ['least' => $this->least(), 'most' => $this->most()]);
    }

    /**
     * The value as people read it, such as "2 hours before" or "Off".
     */
    public function inWords(?int $value): string
    {
        return match (true) {
            $value === null => __('Off'),
            in_array($this, [self::CheckInAgainMinutes, self::InsideMinutes], true) => trans_choice('{0} At once|{1} 1 minute|[2,*] :count minutes', $value),
            default => trans_choice('{0} It starts|{1} 1 hour before|[2,*] :count hours before', $value),
        };
    }
}
