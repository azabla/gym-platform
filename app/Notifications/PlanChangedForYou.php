<?php

namespace App\Notifications;

use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Shared\Money\Money;

/**
 * The desk changed the member's plan (ADR 0078): what it is now and until
 * when, what came off for the part they didn't use, and what is left to pay,
 * or for the gym to give back. It goes by SMS too to a member with no phone
 * signed in to the app, so they have it in writing.
 */
final class PlanChangedForYou extends MemberNotification implements SendableBySms
{
    public static function for(Membership $from, Membership $to, Money $credit, int $classesCancelled): self
    {
        $leftToRefund = Payment::balanceOf($from)->leftToRefund;

        return new self(
            details: [
                'plan' => $to->plan()->firstOrFail()->name,
                'gym' => $to->organization->name,
                'starts_on' => $to->starts_on->toDateString(),
                'ends_on' => $to->ends_on->toDateString(),
                'credit' => $credit->format(),
                'owed' => Payment::balanceOf($to)->balanceDue->format(),
                'refund' => $leftToRefund->isPositive() ? $leftToRefund->format() : null,
                'count' => $classesCancelled,
            ],
            data: ['membership_id' => (string) $to->id],
        );
    }

    public function via(Member $member): array
    {
        $channels = parent::via($member);

        return $member->routeNotificationForPush()->isEmpty() ? [...$channels, SmsChannel::class] : $channels;
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, $this->databaseType($notifiable), $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return $this->details['refund'] === null ? 'plan_changed' : 'plan_changed_with_refund';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Membership;
    }
}
