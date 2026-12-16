<?php

namespace App\Notifications;

use App\Domains\Billing\Models\CashHandover;
use App\Domains\Notifications\Enums\StaffNotificationTopic;

/**
 * A staff member handed cash from their drawer to the one told (ADR 0070),
 * who is to confirm they got it. It opens the handover.
 */
final class CashHandedToYou extends StaffNotification
{
    public static function for(CashHandover $handover): self
    {
        return new self(
            details: [
                'from' => (string) $handover->staff()->first()?->user?->name,
                'amount' => $handover->amount->format(),
                'branch' => (string) $handover->branch()->first()?->name,
            ],
            data: [
                'cash_handover_id' => (string) $handover->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_cash_handed_over';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Cash;
    }
}
