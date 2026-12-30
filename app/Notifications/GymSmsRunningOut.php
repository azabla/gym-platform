<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domains\Notifications\Push\PushChannel;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;

/**
 * The gym has sent most of the SMS its platform plan allows this month, or
 * all of them and others are held (ADR 0084). Each goes once a month, to the
 * owners, in the inbox and by push: a text about texts would be one more.
 */
final class GymSmsRunningOut extends GymBillNotification
{
    public static function for(Organization $gym, int $most, bool $areOut): self
    {
        $month = GymSmsAllowance::monthOf($gym);

        return new self(
            details: [
                'pay_month' => $month->toDateString(),
                'starts_on' => $month->addMonth()->toDateString(),
                'most' => number_format($most),
                'are_out' => $areOut,
            ],
            data: [],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return ($this->details['are_out'] ?? false) === true ? 'staff_sms_out' : 'staff_sms_nearly_out';
    }

    /**
     * @return list<string|class-string>
     */
    public function via(Staff $staff): array
    {
        return ['database', PushChannel::class];
    }
}
