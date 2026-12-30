<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Shifts\Models\LeaveRequest;

/**
 * Someone asks for time off (ADR 0085), for the owners and managers who can
 * answer. It never says what kind, as it can be about their health. It opens
 * the requests.
 */
final class TimeOffAsked extends StaffNotification
{
    use NeverByText;

    public static function for(LeaveRequest $request): self
    {
        return new self(
            details: [
                'name' => (string) $request->staff?->user?->name,
                'count' => (int) $request->starts_on->diffInDays($request->ends_on) + 1,
                'starts_on' => $request->starts_on->toDateString(),
                'ends_on' => $request->ends_on->toDateString(),
            ],
            data: ['leave_request_id' => (string) $request->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_time_off_asked';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Shifts;
    }
}
