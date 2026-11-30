<?php

namespace App\Notifications;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Notifications\Concerns\DescribesClasses;

/**
 * A place in a full class freed up and went to the member, first on its waiting list. (ADR 0055)
 */
final class ClassPlaceForYou extends MemberNotification
{
    use DescribesClasses;

    public static function for(GroupClass $groupClass): self
    {
        return new self(details: self::detailsOf($groupClass), data: ['group_class_id' => (string) $groupClass->id]);
    }

    public function databaseType(object $notifiable): string
    {
        return 'class_place_given';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Classes;
    }
}
