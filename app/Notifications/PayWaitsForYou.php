<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Models\MonthPay;

/**
 * Staff pay of a month waits for an owner to approve it (ADR 0080): told once
 * when the first of it is sent, not for each person. It opens the month.
 */
final class PayWaitsForYou extends StaffNotification
{
    public static function for(MonthPay $pay, Staff $by): self
    {
        return new self(
            details: [
                'by' => (string) $by->user?->name,
                'pay_month' => $pay->month->toDateString(),
            ],
            data: ['pay_to_approve' => $pay->month->format('Y-m')],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_pay_to_approve';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Pay;
    }
}
