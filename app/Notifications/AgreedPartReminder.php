<?php

namespace App\Notifications;

use App\Domains\Billing\Balances\PartStanding;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;

/**
 * A part the member agreed to pay is due in a few days, due today or late
 * (ADR 0077), with what is still owed on it, to pay at the desk or in the
 * app. Like the agreement itself, it goes by SMS to a member with no phone
 * signed in to the app.
 */
final class AgreedPartReminder extends MemberNotification implements SendableBySms
{
    private string $type = '';

    public static function dueSoon(PaymentAgreement $agreement, PartStanding $standing): self
    {
        return self::make($agreement, $standing, 'part_due_soon');
    }

    public static function dueToday(PaymentAgreement $agreement, PartStanding $standing): self
    {
        return self::make($agreement, $standing, 'part_due_today');
    }

    public static function late(PaymentAgreement $agreement, PartStanding $standing): self
    {
        return self::make($agreement, $standing, 'part_late');
    }

    private static function make(PaymentAgreement $agreement, PartStanding $standing, string $type): self
    {
        $notification = new self(
            details: [
                'for' => $agreement->saleName(),
                'gym' => $agreement->organization->name,
                'owed' => $standing->owed->format(),
                'due_on' => $standing->part->due_on->toDateString(),
            ],
            data: ['agreement_id' => (string) $agreement->id, ...PartsAgreedWithYou::saleOf($agreement)],
        );
        $notification->type = $type;

        return $notification;
    }

    public function via(Member $member): array
    {
        $channels = parent::via($member);

        return $member->routeNotificationForPush()->isEmpty() ? [...$channels, SmsChannel::class] : $channels;
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, $this->type, $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return $this->type;
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Payments;
    }
}
