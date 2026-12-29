<?php

namespace App\Notifications;

use App\Domains\Organizations\Models\Organization;
use App\Domains\PlatformBilling\Models\GymExtra;

/**
 * Something the platform gave the gym on top of its plan ends in a few days,
 * or has ended because the platform ended it (ADR 0083).
 */
final class PlatformExtraEnds extends GymBillNotification
{
    public static function for(GymExtra $extra, Organization $gym): self
    {
        return new self(
            details: [
                'extra' => PlatformExtraGiven::named($extra),
                'ends_on' => $extra->ends_on?->toDateString() ?? '',
                'has_ended' => ! $extra->isRunningOn($gym->today()),
            ],
            data: ['gym_extra_id' => (string) $extra->getKey()],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return ($this->details['has_ended'] ?? false) === true ? 'staff_extra_ended' : 'staff_extra_ending';
    }
}
