<?php

namespace App\Notifications;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Notifications\Enums\StaffNotificationTopic;

/**
 * A repeating offer or announcement the staff member made stopped by
 * itself, as its audience was archived (ADR 0066). It opens the repeat.
 */
final class RepeatStopped extends StaffNotification
{
    public static function forOffer(RepeatingOffer $repeating): self
    {
        return new self(
            details: ['name' => $repeating->offer, 'audience' => (string) $repeating->audience?->name],
            data: ['repeating_offer_id' => (string) $repeating->id],
        );
    }

    public static function forAnnouncement(RepeatingAnnouncement $repeating): self
    {
        return new self(
            details: ['name' => $repeating->title, 'audience' => (string) $repeating->audience?->name],
            data: ['repeating_announcement_id' => (string) $repeating->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_repeat_stopped';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Offers;
    }
}
