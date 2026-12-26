<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Payroll\Models\SalaryAdvance;

/**
 * The staff member was given an advance on their salary (ADR 0080), and the
 * month it starts coming off their pay. It never says how much, as it can
 * show on a locked phone. It opens their own pay.
 */
final class AdvanceGivenToYou extends StaffNotification
{
    public static function for(SalaryAdvance $advance): self
    {
        return new self(
            details: ['pay_month' => $advance->first_month->toDateString()],
            data: ['salary_advance_id' => (string) $advance->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_advance_given';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Pay;
    }
}
