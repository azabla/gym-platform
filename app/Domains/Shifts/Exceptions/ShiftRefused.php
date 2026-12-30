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

    public static function lastsNoTime(string $field): self
    {
        return new self(__('A shift can\'t end at the time it starts.'), $field);
    }

    public static function notAtTheirBranch(string $field): self
    {
        return new self(__('Choose a branch this person works at.'), $field);
    }

    public static function hoursOverlap(string $field = 'hours'): self
    {
        return new self(__('Two of these hours overlap.'), $field);
    }

    public static function overlapsAnother(string $field): self
    {
        return new self(__('This person already has a shift at that time.'), $field);
    }

    public static function inThePast(string $field): self
    {
        return new self(__('A shift can start now at the earliest.'), $field);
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
        return new self(__('This shift has started, so it can\'t change.'), 'shift');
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

    public static function timeOffTooLong(int $days): self
    {
        return new self(__('Time off can last up to :days days. Add the rest after it.', ['days' => $days]), 'ends_on');
    }

    public static function trainersTimeOffInThePast(): self
    {
        return new self(__('Time off can start today at the earliest.'), 'starts_on');
    }

    public static function askedAlready(): self
    {
        return new self(__('You asked for time off on some of these days already. Take that back first.'), 'starts_on');
    }

    public static function swapShiftGone(): self
    {
        return new self(__('One of these shifts has started, moved or gone, so it can\'t be swapped.'), 'shift_id');
    }

    public static function swapsAreBetweenColleagues(): self
    {
        return new self(__('Shifts are swapped between colleagues with the same role.'), 'colleague_staff_id');
    }

    public static function inAnotherSwap(): self
    {
        return new self(__('One of these shifts is in another swap already. That one is answered or taken back first.'), 'shift_id');
    }

    public static function nobodyCouldTakeIt(): self
    {
        return new self(__('No colleague could take this shift: they are off or work then.'), 'shift_id');
    }

    public static function doesNotWorkThere(string $name): self
    {
        return new self(__(':name doesn\'t work at that branch.', ['name' => $name]), 'colleague_staff_id');
    }

    public static function isOffThen(string $name): self
    {
        return new self(__(':name has time off that day.', ['name' => $name]), 'colleague_staff_id');
    }

    public static function worksThen(string $name): self
    {
        return new self(__(':name already works at that time.', ['name' => $name]), 'colleague_staff_id');
    }

    public static function noLongerWaiting(): self
    {
        return new self(__('This was answered or taken back already.'), 'request');
    }

    public static function timeOffTooLongAgo(int $days): self
    {
        return new self(__('Time off can be recorded up to :days days back.', ['days' => $days]), 'starts_on');
    }
}
