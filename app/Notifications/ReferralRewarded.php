<?php

namespace App\Notifications;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;

/**
 * A friend the member sent has joined, and here is their reward (ADR 0076):
 * a promo code of their own. It doesn't name the friend, whose joining is
 * theirs to tell. By SMS too to a member with no phone signed in to the
 * app, as for any code given.
 */
final class ReferralRewarded extends MemberNotification implements SendableBySms
{
    public static function for(PromoCode $promoCode): self
    {
        return new self(
            details: [
                'code' => $promoCode->code,
                'discount' => PromoCodeGiven::discountOf($promoCode->discount),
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
        return MessageText::smsTo($notifiable, 'referral_rewarded', $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return 'referral_rewarded';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Announcements;
    }
}
