<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\Concerns\DescribesTrainingSessions;
use App\Notifications\Concerns\SaysWhen;

/**
 * The member's booked session starts soon, today or within two days, as the gym
 * chose (ADR 0082). (ADR 0052)
 */
final class TrainingSessionSoon extends MemberNotification
{
    use DescribesTrainingSessions;
    use SaysWhen;

    public static function for(TrainingSession $session): self
    {
        $details = self::detailsOf($session);

        return new self(details: [...$details, 'when' => self::when($session->organization_id, $details['session_on'])], data: self::dataOf($session));
    }

    public function databaseType(object $notifiable): string
    {
        return 'training_session_reminder';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Training;
    }
}
