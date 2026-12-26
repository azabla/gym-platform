<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Payroll\Models\MonthPay;

/**
 * The staff member's month of pay was marked paid (ADR 0080). It never says
 * how much, as it can show on a locked phone. It opens their own pay.
 */
final class YouWerePaid extends StaffNotification
{
    public static function for(MonthPay $pay): self
    {
        return new self(
            details: [
                'pay_month' => $pay->month->toDateString(),
                // None when the month came to nothing, as an advance can take it all.
                'count' => $pay->expense_id === null ? 0 : 1,
            ],
            data: ['month_pay_id' => (string) $pay->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_paid';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Pay;
    }
}
