<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\Concerns\DescribesTrainingSessions;

/**
 * The gym cancelled the member's session, which goes back to their training. (ADR 0052)
 */
final class TrainingSessionCancelledByTheGym extends MemberNotification
{
    use DescribesTrainingSessions;

    public static function for(TrainingSession $session): self
    {
        return new self(details: self::detailsOf($session), data: self::dataOf($session));
    }

    public function databaseType(object $notifiable): string
    {
        return 'training_session_cancelled';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Training;
    }
}
