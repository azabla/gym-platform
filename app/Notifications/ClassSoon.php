<?php

namespace App\Notifications;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Notifications\Concerns\DescribesClasses;
use App\Notifications\Concerns\SaysWhen;

/**
 * The member's class starts soon, today or within two days, as the gym
 * chose (ADR 0082). (ADR 0055)
 */
final class ClassSoon extends MemberNotification
{
    use DescribesClasses;
    use SaysWhen;

    public static function for(GroupClass $groupClass): self
    {
        $details = self::detailsOf($groupClass);

        return new self(details: [...$details, 'when' => self::when($groupClass->organization_id, $details['session_on'])], data: ['group_class_id' => (string) $groupClass->id]);
    }

    public function databaseType(object $notifiable): string
    {
        return 'class_reminder';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Classes;
    }
}
