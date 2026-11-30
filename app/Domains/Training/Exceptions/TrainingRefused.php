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

    public static function packAlreadyCancelled(): self
    {
        return new self(__('This training is already cancelled.'), 'training_pack');
    }
}
