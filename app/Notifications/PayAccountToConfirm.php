<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Staff;

/**
 * Someone's bank account waits for an owner to confirm it (ADR 0086). It
 * opens the bank accounts.
 */
final class PayAccountToConfirm extends StaffNotification
{
    use NeverByText;

    public static function for(Staff $person, string $lastFour): self
    {
        return new self(
            details: ['name' => (string) $person->user?->name, 'last_four' => $lastFour],
            data: ['pay_account_to_confirm' => (string) $person->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_pay_account_to_confirm';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Pay;
    }
}
