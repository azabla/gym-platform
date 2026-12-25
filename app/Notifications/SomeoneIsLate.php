<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shifts\Models\Shift;

/**
 * Someone hasn't clocked in for a shift that started longer ago than the gym
 * lets pass (ADR 0079), for the branch's owners and managers to find out
 * where they are or put someone else on. Once a shift. It opens the rota.
 */
final class SomeoneIsLate extends StaffNotification
{
    public static function for(Shift $shift): self
    {
        $timezone = Organization::query()->findOrFail($shift->organization_id)->timezone;

        return new self(
            details: [
                'name' => (string) $shift->staff?->user?->name,
                'branch' => (string) $shift->branch?->name,
                'from' => $shift->starts_at->setTimezone($timezone)->format('H:i'),
            ],
            data: ['shift_id' => (string) $shift->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_late';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Shifts;
    }
}
