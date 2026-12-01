<?php

namespace App\Notifications;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Notifications\Concerns\DescribesClasses;

/**
 * The gym cancelled a class the member booked or was waiting for. (ADR 0055)
 */
final class ClassCancelledByTheGym extends MemberNotification
{
    use DescribesClasses;

    public static function for(GroupClass $groupClass): self
    {
        return new self(details: self::detailsOf($groupClass), data: ['group_class_id' => (string) $groupClass->id]);
    }

    public function databaseType(object $notifiable): string
    {
        return 'class_cancelled';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Classes;
    }
}
