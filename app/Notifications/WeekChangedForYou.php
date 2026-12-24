<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;

/**
 * Someone else changed the staff member's usual week (ADR 0079): who, and
 * their next shift, if they have one. It opens their own shifts.
 */
final class WeekChangedForYou extends StaffNotification
{
    public static function for(Staff $staff, Staff $by, CarbonImmutable $now): self
    {
        $gym = Organization::query()->findOrFail($staff->organization_id);
        $next = Shift::query()->with('branch')->where('staff_id', $staff->id)->onTheRota()->where('starts_at', '>', $now->utc())->orderBy('starts_at')->first();

        return new self(
            details: [
                'by' => (string) $by->user?->name,
                'count' => $next === null ? 0 : 1,
                'session_on' => ($next === null ? $gym->today() : $next->day)->toDateString(),
                'from' => $next?->starts_at->setTimezone($gym->timezone)->format('H:i'),
                'until' => $next?->ends_at->setTimezone($gym->timezone)->format('H:i'),
                'branch' => (string) $next?->branch?->name,
            ],
            data: ['shifts_from' => ($next === null ? $gym->today() : $next->day)->toDateString()],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_week_changed';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Shifts;
    }
}
