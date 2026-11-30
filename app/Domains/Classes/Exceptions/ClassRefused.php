<?php

declare(strict_types=1);

namespace App\Domains\Classes\Exceptions;

use DomainException;

/**
 * Something group classes don't allow (ADR 0055). The refusal checks on the
 * Classes models decide, so the API, the members app and the staff panel
 * refuse the same things. The field names the request field the message
 * belongs to.
 */
final class ClassRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function classTypeArchived(): self
    {
        return new self(__('This class is archived.'), 'class_type_id');
    }

    public static function notATrainer(): self
    {
        return new self(__('Choose a trainer who works at this branch.'), 'trainer_staff_id');
    }

    public static function unknownLength(): self
    {
        return new self(__('Choose a class length from the list.'), 'minutes');
    }

    public static function tooManyPlaces(int $most): self
    {
        return new self(__('A class has from 1 to :most places.', ['most' => $most]), 'capacity');
    }

    public static function fewerPlacesThanBooked(int $booked): self
    {
        return new self(__(':booked members are booked already. Keep at least that many places.', ['booked' => $booked]), 'capacity');
    }

    public static function startsInThePast(): self
    {
        return new self(__('Choose a time that hasn\'t passed.'), 'starts_at');
    }

    public static function datesOutOfOrder(): self
    {
        return new self(__('The last day can\'t be before the first.'), 'ends_on');
    }

    public static function alreadyCancelled(): self
    {
        return new self(__('This class is cancelled.'), 'group_class');
    }

    public static function alreadyStarted(): self
    {
        return new self(__('This class has already started.'), 'group_class');
    }

    public static function alreadyStopped(): self
    {
        return new self(__('This timetable slot is already stopped.'), 'class_schedule');
    }
}
