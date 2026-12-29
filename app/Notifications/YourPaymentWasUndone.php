<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Payroll\Models\MonthPay;

/**
 * The staff member's month of pay is no longer marked paid (ADR 0080), after
 * they were told it was. It says neither how much nor why, as it can show on
 * a locked phone. It opens their own pay.
 */
final class YourPaymentWasUndone extends StaffNotification
{
    public static function for(MonthPay $pay): self
    {
        return new self(
            details: ['pay_month' => $pay->month->toDateString()],
            data: ['month_pay_id' => (string) $pay->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_payment_undone';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Pay;
    }
}
