<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Exceptions;

use DomainException;

/**
 * Something about clocking in or out that isn't allowed (ADR 0079). The
 * checks on ClockIn decide, so the API and the staff panel refuse the same
 * things. The field names the request field the message belongs to.
 */
final class ClockInRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function notAtTheirBranch(): self
    {
        return new self(__('Choose a branch this person works at.'), 'branch_id');
    }

    public static function alreadyIn(): self
    {
        return new self(__('You are clocked in already. Clock out first.'), 'code');
    }

    public static function notIn(): self
    {
        return new self(__('You aren\'t clocked in.'), 'code');
    }

    public static function noScreen(string $branch): self
    {
        return new self(__('No screen shows the clock-in code at :branch. Ask a manager to record your time.', ['branch' => $branch]), 'code');
    }

    public static function wrongCode(string $branch): self
    {
        return new self(__('That isn\'t the code on the screen at :branch now. It changes every minute.', ['branch' => $branch]), 'code');
    }

    public static function tooManyWrongCodes(int $minutes): self
    {
        return new self(trans_choice('Too many wrong codes. Try again in :count minute.|Too many wrong codes. Try again in :count minutes.', $minutes), 'code');
    }

    public static function inTheFuture(string $field): self
    {
        return new self(__('This time hasn\'t come yet.'), $field);
    }

    public static function outOfOrder(): self
    {
        return new self(__('They can\'t have gone before they came.'), 'clocked_out_at');
    }

    public static function tooLong(): self
    {
        return new self(__('That is more than 24 hours. Enter when they went.'), 'clocked_out_at');
    }

    public static function tooLongAgo(int $days): self
    {
        return new self(__('Times can be recorded or corrected up to :days days back.', ['days' => $days]), 'clocked_in_at');
    }

    public static function overlapsAnother(): self
    {
        return new self(__('This person is already clocked in for part of that time.'), 'clocked_in_at');
    }

    public static function removed(): self
    {
        return new self(__('This clock-in was removed.'), 'clock_in');
    }
}
