<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\Concerns\DescribesTrainingSessions;

/**
 * A member cancelled their session in the app; their trainer is told. (ADR 0052)
 */
final class MemberCancelledSession extends StaffNotification
{
    use DescribesTrainingSessions;

    public static function for(TrainingSession $session): self
    {
        return new self(details: self::detailsOf($session), data: self::dataOf($session));
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_session_cancelled';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Training;
    }
}
