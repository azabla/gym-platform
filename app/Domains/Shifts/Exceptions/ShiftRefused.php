<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Exceptions;

use DomainException;

/**
 * Something the rota doesn't allow (ADR 0079). The refusal checks on the
 * Shifts models decide, so the API and the staff panel refuse the same
 * things. The field names the request field the message belongs to.
 */
final class ShiftRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function staffArchived(): self
    {
        return new self(__('This staff member is archived.'), 'staff_id');
    }

    public static function trainersKeepTrainerHours(): self
    {
        return new self(__('A trainer\'s shifts follow their Trainer hours and time off. Change them there.'), 'staff_id');
    }

    public static function lastsNoTime(string $field = 'ends_at'): self
    {
        return new self(__('A shift can\'t end at the time it starts.'), $field);
    }

    public static function notAtTheirBranch(string $field = 'branch_id'): self
    {
        return new self(__('Choose a branch this person works at.'), $field);
    }

    public static function hoursOverlap(): self
    {
        return new self(__('Two of these hours overlap.'), 'hours');
    }

    public static function overlapsAnother(): self
    {
        return new self(__('This person already has a shift at that time.'), 'starts_at');
    }

    public static function inThePast(): self
    {
        return new self(__('A shift can start now at the earliest.'), 'starts_at');
    }

    public static function tooFarAhead(int $weeks): self
    {
        return new self(__('Days can be changed up to :weeks weeks ahead. Use time off for days further on.', ['weeks' => $weeks]), 'day');
    }

    public static function hasTimeOff(): self
    {
        return new self(__('This person has time off that day. Remove it first.'), 'day');
    }

    public static function alreadyStarted(): self
    {
        return new self(__('This shift has started, so its hours can\'t change.'), 'shift');
    }

    public static function alreadyTakenOff(): self
    {
        return new self(__('This shift is already off the rota.'), 'shift');
    }

    public static function notChanged(): self
    {
        return new self(__('This day follows the week already.'), 'shift');
    }

    public static function datesOutOfOrder(): self
    {
        return new self(__('The last day can\'t be before the first.'), 'ends_on');
    }

    public static function timeOffTooLongAgo(int $days): self
    {
        return new self(__('Time off can be recorded up to :days days back.', ['days' => $days]), 'starts_on');
    }
}
