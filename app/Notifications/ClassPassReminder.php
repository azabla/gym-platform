<?php

namespace App\Notifications;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Notifications\Enums\NotificationTopic;

/**
 * The member's class pass is nearly used up, used up, or ends in a few days
 * with classes still to book, so they can buy another in the app (ADR 0059).
 */
final class ClassPassReminder extends MemberNotification
{
    private string $type = '';

    public static function runningLow(ClassPass $pass): self
    {
        return self::make($pass, 'class_pass_running_low', []);
    }

    public static function usedUp(ClassPass $pass): self
    {
        return self::make($pass, 'class_pass_used_up', []);
    }

    public static function ending(ClassPass $pass, int $daysLeft): self
    {
        return self::make($pass, 'class_pass_ending', [
            'ends_on' => $pass->ends_on->toDateString(),
            'count' => $daysLeft,
            'left' => $pass->classesLeftToBook(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function make(ClassPass $pass, string $type, array $details): self
    {
        $notification = new self(
            details: [
                'pass' => $pass->typeName(),
                'gym' => $pass->organization->name,
                ...$details,
            ],
            data: [
                'class_pass_id' => (string) $pass->id,
                'class_pass_type_id' => (string) $pass->class_pass_type_id,
            ],
        );
        $notification->type = $type;

        return $notification;
    }

    public function databaseType(object $notifiable): string
    {
        return $this->type;
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Classes;
    }
}
