<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Notifications\Push\PushChannel;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Support\Facades\Notification;

/**
 * The platform closed the gym for good (ADR 0048): its owners can download
 * its data from the staff panel until the day it is erased. Only owners get
 * it, by every way, and a closed gym's pause never holds it back. It also
 * reminds them a week before that day.
 */
final class GymClosed extends StaffNotification
{
    public static function for(Organization $gym, bool $reminder = false): self
    {
        return new self(
            details: [
                'erase_on' => $gym->erase_on?->toDateString() ?? '',
                'reminder' => $reminder,
            ],
            data: [],
        );
    }

    /**
     * Send it to each owner of the gym.
     */
    public function toOwnersOf(Organization $gym): void
    {
        $owners = Staff::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->where('role', StaffRole::Owner)
            ->with(['user', 'organization'])
            ->get();

        Notification::send($owners, $this);
    }

    public function databaseType(object $notifiable): string
    {
        return ($this->details['reminder'] ?? false) === true ? 'staff_gym_erased_soon' : 'staff_gym_closed';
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
