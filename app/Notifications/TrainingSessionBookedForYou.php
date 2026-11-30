<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\Concerns\DescribesTrainingSessions;

/**
 * A session was booked for the member, or the one they asked for confirmed: with whom, when and where. (ADR 0052)
 */
final class TrainingSessionBookedForYou extends MemberNotification
{
    use DescribesTrainingSessions;

    public static function for(TrainingSession $session): self
    {
        return new self(details: self::detailsOf($session), data: self::dataOf($session));
    }

    public function databaseType(object $notifiable): string
    {
        return 'training_session_booked';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Training;
    }
}
