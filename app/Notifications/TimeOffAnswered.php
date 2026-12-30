<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Shifts\Enums\RequestStatus;
use App\Domains\Shifts\Models\LeaveRequest;

/**
 * The time off someone asked for was approved or refused (ADR 0085), for
 * them. Why it was refused is on the request it opens.
 */
final class TimeOffAnswered extends StaffNotification
{
    use NeverByText;

    public static function for(LeaveRequest $request): self
    {
        return new self(
            details: [
                'by' => (string) $request->answeredBy?->user?->name,
                'approved' => $request->status === RequestStatus::Approved,
                'count' => (int) $request->starts_on->diffInDays($request->ends_on) + 1,
                'starts_on' => $request->starts_on->toDateString(),
                'ends_on' => $request->ends_on->toDateString(),
            ],
            data: ['leave_request_id' => (string) $request->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return $this->details['approved'] === true ? 'staff_time_off_approved' : 'staff_time_off_refused';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Shifts;
    }
}
