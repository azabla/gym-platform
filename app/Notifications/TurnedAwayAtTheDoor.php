<?php

namespace App\Notifications;

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Notifications\Enums\StaffNotificationTopic;

/**
 * A member was turned away at the branch's door (ADR 0050), so a manager
 * can catch them at the desk: who, why and where. It opens the member.
 */
final class TurnedAwayAtTheDoor extends StaffNotification
{
    public static function for(CheckIn $checkIn): self
    {
        return new self(
            details: [
                'member' => (string) $checkIn->member?->full_name,
                'reason' => ['translate' => $checkIn->reason_code?->label() ?? ''],
                'branch' => (string) $checkIn->branch?->name,
            ],
            data: [
                'member_id' => (string) $checkIn->member_id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_turned_away';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::TurnedAway;
    }
}
