<?php

namespace App\Notifications;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Notifications\Enums\StaffNotificationTopic;

/**
 * An offer the staff member scheduled for later was given (ADR 0064): its
 * name, how many members got a code and how many were skipped. It opens the
 * scheduled offer.
 */
final class OfferGivenToMembers extends StaffNotification
{
    public static function for(ScheduledOffer $scheduledOffer): self
    {
        return new self(
            details: [
                'offer' => $scheduledOffer->offer,
                'count' => (int) $scheduledOffer->given_count,
                'skipped' => (int) $scheduledOffer->skipped_count,
            ],
            data: [
                'scheduled_offer_id' => (string) $scheduledOffer->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_offer_given';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Offers;
    }
}
