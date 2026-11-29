<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Notifications\Push\PushChannel;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use Illuminate\Support\Facades\Notification;

/**
 * A platform admin opened the gym's staff panel to help, read-only (ADR
 * 0048): who, why and until when. Only owners get it, and they can't turn it
 * off: it comes to the inbox, by push and by SMS at once, day or night, and
 * even while the gym is paused, as that is when it is often opened.
 */
final class SupportVisitStarted extends StaffNotification
{
    public static function for(SupportVisit $visit, Organization $gym): self
    {
        return new self(
            details: [
                'admin' => $visit->admin->name,
                'reason' => $visit->reason,
                'until' => $visit->ends_at->setTimezone($gym->timezone)->format('H:i'),
            ],
            data: [
                'support_visit_id' => (string) $visit->id,
            ],
        );
    }

    /**
     * Send it to each owner of the visit's gym.
     */
    public function toOwnersOf(SupportVisit $visit): void
    {
        $owners = Staff::query()->acrossOrganizations()
            ->where('organization_id', $visit->organization_id)
            ->where('role', StaffRole::Owner)
            ->with(['user', 'organization'])
            ->get();

        Notification::send($owners, $this);
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_support_visit';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::PlatformSupport;
    }

    /**
     * @return list<string|class-string>
     */
    public function via(Staff $staff): array
    {
        return ['database', PushChannel::class, SmsChannel::class];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return true;
    }
}
