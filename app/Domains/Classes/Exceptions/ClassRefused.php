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

    public static function notBooked(): self
    {
        return new self(__('This place isn\'t booked.'), 'class_booking');
    }

    public static function tooLateToCancel(int $hours): self
    {
        return new self(__('A class can be cancelled in the app up to :hours hours before. Call the gym.', ['hours' => $hours]), 'class_booking');
    }

    public static function memberArchived(): self
    {
        return new self(__('This member is archived.'), 'member_id');
    }

    public static function alreadyBooked(): self
    {
        return new self(__('This member already has a place in this class.'), 'member_id');
    }

    public static function notInPlan(): self
    {
        return new self(__('No valid membership or class pass that day includes this class at this branch.'), 'member_id');
    }

    /**
     * The member's visit pack includes the class but has no visit free for
     * its day, booked classes counted (ADR 0063).
     */
    public static function noVisitsLeft(): self
    {
        return new self(__('No visits left on the member\'s visit pack, counting classes booked. Cancel one, sell a class pass, or renew.'), 'member_id');
    }

    public static function noClassesLeftOnPass(): self
    {
        return new self(__('No class is left on the member\'s class pass. Sell another, or cancel a place booked with it.'), 'member_id');
    }

    public static function anotherClassThen(): self
    {
        return new self(__('This member has another class then.'), 'member_id');
    }

    public static function notStartedYet(): self
    {
        return new self(__('Who came can be marked once the class has started.'), 'group_class');
    }

    public static function trainerOff(string $day): self
    {
        return new self(__('The trainer is off on :day.', ['day' => $day]), 'trainer_staff_id');
    }

    public static function trainerHasASession(string $when): self
    {
        return new self(__('The trainer has a personal training session at :when.', ['when' => $when]), 'trainer_staff_id');
    }

    public static function trainerTeachesAnotherClass(string $when): self
    {
        return new self(__('The trainer teaches another class at :when.', ['when' => $when]), 'trainer_staff_id');
    }

    /**
     * @param  list<string>  $days
     */
    public static function trainerTakenOn(array $days): self
    {
        $shown = array_slice($days, 0, 5);
        $more = count($days) - count($shown);

        return new self(
            $more > 0
                ? __('The trainer is taken on :days and :more more days. Move what clashes, or choose another trainer.', ['days' => implode(', ', $shown), 'more' => $more])
                : __('The trainer is taken on :days. Move what clashes, or choose another trainer.', ['days' => implode(', ', $shown)]),
            'trainer_staff_id',
        );
    }

    public static function passTypeArchived(): self
    {
        return new self(__('This class pass is no longer on sale.'), 'class_pass_type_id');
    }

    public static function passTypeNotSoldAtBranch(): self
    {
        return new self(__('This class pass isn\'t sold at this branch.'), 'class_pass_type_id');
    }

    public static function passAlreadyCancelled(): self
    {
        return new self(__('This class pass is already cancelled.'), 'class_pass');
    }

    public static function alreadyStopped(): self
    {
        return new self(__('This timetable slot is already stopped.'), 'class_schedule');
    }
}
