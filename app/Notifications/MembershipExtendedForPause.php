<?php

namespace App\Notifications;

use App\Domains\Memberships\Models\Membership;
use App\Domains\Notifications\Enums\NotificationTopic;

/**
 * The gym was paused, so the member's membership got the days back: by how
 * many, and its new end date (ADR 0048).
 */
final class MembershipExtendedForPause extends MemberNotification
{
    public static function for(Membership $membership, int $days): self
    {
        return new self(
            details: [
                'plan' => $membership->plan->name,
                'gym' => $membership->organization->name,
                'days' => (string) $days,
                'membership_ends_on' => $membership->ends_on->toDateString(),
            ],
            data: [
                'membership_id' => (string) $membership->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'membership_extended_for_pause';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Membership;
    }
}
