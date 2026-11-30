<?php

declare(strict_types=1);

namespace App\Domains\Training\Exceptions;

use DomainException;

/**
 * Something personal training doesn't allow (ADR 0052). The refusal checks on
 * the Training models decide, so the API, the members app and the staff panel
 * refuse the same things. The field names the request field the message
 * belongs to.
 */
final class TrainingRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function packageArchived(): self
    {
        return new self(__('This training package is no longer on sale.'), 'training_package_id');
    }

    public static function packageNotSoldAtBranch(): self
    {
        return new self(__('This training package isn\'t sold at this branch.'), 'training_package_id');
    }

    public static function notATrainer(): self
    {
        return new self(__('Choose a trainer who works at this branch.'), 'trainer_staff_id');
    }

    public static function startsInThePast(): self
    {
        return new self(__('Training can start today at the earliest.'), 'starts_on');
    }

    public static function memberArchived(): self
    {
        return new self(__('This member is archived.'), 'member_id');
    }

    public static function cannotBook(): self
    {
        return new self(__('No more sessions can be booked on this training: it is cancelled, ended or used up.'), 'training_pack');
    }

    public static function noSessionsLeft(): self
    {
        return new self(__('Every session of this training is used or already booked.'), 'training_pack');
    }

    public static function outsideTheTrainingDays(string $from, string $to): self
    {
        return new self(__('Book a session between :from and :to, while the training runs.', ['from' => $from, 'to' => $to]), 'starts_at');
    }

    public static function inThePast(): self
    {
        return new self(__('Choose a time that hasn\'t passed.'), 'starts_at');
    }

    public static function trainerBusy(): self
    {
        return new self(__('The trainer already has a session then.'), 'starts_at');
    }

    public static function unknownLength(): self
    {
        return new self(__('Choose a session length from the list.'), 'minutes');
    }

    public static function sessionNotBooked(): self
    {
        return new self(__('This session isn\'t booked.'), 'training_session');
    }

    public static function sessionNotStarted(): self
    {
        return new self(__('A session can be marked once it has started.'), 'training_session');
    }

    public static function tooLateToCancel(int $hours): self
    {
        return new self(__('A session can be cancelled in the app up to :hours hours before. Call the gym.', ['hours' => $hours]), 'training_session');
    }

    public static function notAskedFor(): self
    {
        return new self(__('This session isn\'t waiting for an answer.'), 'training_session');
    }

    public static function packAlreadyCancelled(): self
    {
        return new self(__('This training is already cancelled.'), 'training_pack');
    }
}
