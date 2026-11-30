<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\Concerns\DescribesTrainingSessions;

/**
 * The session the member asked for was declined; they can ask for another time. (ADR 0052)
 */
final class TrainingSessionDeclinedForYou extends MemberNotification
{
    use DescribesTrainingSessions;

    public static function for(TrainingSession $session): self
    {
        return new self(details: self::detailsOf($session), data: self::dataOf($session));
    }

    public function databaseType(object $notifiable): string
    {
        return 'training_session_declined';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Training;
    }
}
