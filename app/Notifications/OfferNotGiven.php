<?php

namespace App\Notifications;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Notifications\Enums\StaffNotificationTopic;

/**
 * An offer the staff member scheduled for an audience wasn't given: the
 * audience held more than 500 members when it was due (ADR 0065). It
 * opens the scheduled offer.
 */
final class OfferNotGiven extends StaffNotification
{
    public static function for(ScheduledOffer $scheduledOffer): self
    {
        return new self(
            details: [
                'offer' => $scheduledOffer->offer,
                'count' => (int) $scheduledOffer->not_given_count,
                'audience' => (string) $scheduledOffer->audience?->name,
            ],
            data: [
                'scheduled_offer_id' => (string) $scheduledOffer->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_offer_not_given';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Offers;
    }
}
