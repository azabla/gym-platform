<?php

namespace App\Notifications;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Shared\Money\Money;

/**
 * The gym gave the member a promo code of their own (ADR 0061). It goes by
 * SMS too to a member with no phone signed in to the app, who would
 * otherwise never see it.
 */
final class PromoCodeGiven extends MemberNotification implements SendableBySms
{
    public static function for(PromoCode $promoCode): self
    {
        return new self(
            details: [
                'code' => $promoCode->code,
                'discount' => self::discountOf($promoCode->discount),
                'gym' => $promoCode->organization->name,
                'ends_on' => $promoCode->ends_on?->toDateString(),
            ],
            data: [
                'promo_code_id' => (string) $promoCode->id,
                'code' => $promoCode->code,
            ],
        );
    }

    public function via(Member $member): array
    {
        $channels = parent::via($member);

        return $member->routeNotificationForPush()->isEmpty() ? [...$channels, SmsChannel::class] : $channels;
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, 'promo_code_given', $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return 'promo_code_given';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Announcements;
    }

    /**
     * "20%" as it is, and an amount as money: "500.00 ETB".
     */
    private static function discountOf(string $discount): string
    {
        return str_ends_with($discount, '%') ? $discount : Money::of($discount)->format();
    }
}
