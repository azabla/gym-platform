<?php

namespace App\Notifications;

use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Staff;

/**
 * A staff message only for the inbox and push, whatever the staff member
 * chose for its topic: asking and answering between staff would use up the
 * gym's SMS (ADR 0085).
 */
trait NeverByText
{
    /**
     * @return list<string|class-string>
     */
    public function via(Staff $staff): array
    {
        return array_values(array_diff(parent::via($staff), [SmsChannel::class]));
    }
}
