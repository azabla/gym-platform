<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayAccountNews;

/**
 * Someone else entered, confirmed, refused or removed the account the staff
 * member is paid to (ADR 0086), so nobody changes it without them knowing.
 * Only its last 4 digits are in it. It opens their own pay.
 */
final class YourPayAccountChanged extends StaffNotification
{
    use NeverByText;

    public static function for(PayAccountNews $news, string $lastFour, Staff $by): self
    {
        return new self(
            details: ['type' => "staff_pay_account_{$news->value}", 'by' => (string) $by->user?->name, 'last_four' => $lastFour],
            data: ['my_pay_account' => '1'],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return (string) $this->details['type'];
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Pay;
    }
}
