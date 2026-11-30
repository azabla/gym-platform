<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\Concerns\DescribesTrainingSessions;

/**
 * A member asked for a session in the app, for their trainer to confirm or decline. (ADR 0052)
 */
final class MemberAskedForSession extends StaffNotification
{
    use DescribesTrainingSessions;

    public static function for(TrainingSession $session): self
    {
        return new self(details: self::detailsOf($session), data: self::dataOf($session));
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_session_asked';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Training;
    }
}
