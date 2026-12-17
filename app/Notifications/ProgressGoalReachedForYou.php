<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Training\Models\ProgressGoal;

/**
 * A measurement reached the member's goal, such as 75.0 kg (ADR 0074). In
 * the app only, never by SMS.
 */
final class ProgressGoalReachedForYou extends MemberNotification
{
    public static function for(ProgressGoal $goal): self
    {
        return new self(
            details: [
                'target' => $goal->measure->format($goal->target),
                'gym' => $goal->organization->name,
            ],
            data: [
                'goal_id' => (string) $goal->id,
                'measure' => $goal->measure->value,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'progress_goal_reached';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Training;
    }
}
