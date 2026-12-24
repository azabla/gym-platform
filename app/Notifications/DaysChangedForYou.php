<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;

/**
 * Someone else changed the staff member's shifts on a day, or on several in a
 * row, by hand or with time off (ADR 0079): who, and what they work on those
 * days now. It opens their own shifts.
 */
final class DaysChangedForYou extends StaffNotification
{
    public static function for(Staff $staff, CarbonImmutable $firstDay, CarbonImmutable $lastDay, Staff $by): self
    {
        $timezone = Organization::query()->findOrFail($staff->organization_id)->timezone;
        $shifts = Shift::query()->with('branch')->where('staff_id', $staff->id)->onTheRota()->onDays($firstDay, $lastDay)->orderBy('starts_at')->get();
        $first = $shifts->first();

        return new self(
            details: [
                'by' => (string) $by->user?->name,
                'count' => $shifts->count(),
                'starts_on' => $firstDay->toDateString(),
                'ends_on' => $lastDay->toDateString(),
                'from' => $first?->starts_at->setTimezone($timezone)->format('H:i'),
                'until' => $first?->ends_at->setTimezone($timezone)->format('H:i'),
                'branch' => (string) $first?->branch?->name,
            ],
            data: ['shifts_from' => $firstDay->toDateString()],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return $this->details['starts_on'] === $this->details['ends_on'] ? 'staff_day_changed' : 'staff_days_changed';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Shifts;
    }
}
