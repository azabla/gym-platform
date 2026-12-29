<?php

namespace App\Notifications;

use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SentPastTheLimit;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Organization;

/**
 * The gym will erase the member's details on a day, as asked (ADR 0049): by
 * SMS too, as the member's app sign-in may already be gone, so a mistake
 * can be caught at the gym in time.
 */
final class MemberErasureScheduled extends MemberNotification implements SendableBySms, SentPastTheLimit
{
    public static function for(Member $member, Organization $gym): self
    {
        return new self(
            details: [
                'gym' => $gym->name,
                'erase_on' => $member->erase_on?->toDateString() ?? '',
            ],
            data: [],
        );
    }

    /**
     * @return list<string|class-string>
     */
    public function via(Member $member): array
    {
        return [...parent::via($member), SmsChannel::class];
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, 'member_erasure_scheduled', $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return 'member_erasure_scheduled';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Membership;
    }
}
