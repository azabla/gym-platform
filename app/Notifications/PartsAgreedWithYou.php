<?php

namespace App\Notifications;

use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Shared\Money\Money;
use LogicException;

/**
 * What the member and the desk agreed about paying in parts (ADR 0077): how
 * much in how many parts, and the first of them. It goes by SMS too to a
 * member with no phone signed in to the app, so they have it in writing.
 */
final class PartsAgreedWithYou extends MemberNotification implements SendableBySms
{
    public static function for(PaymentAgreement $agreement): self
    {
        $parts = $agreement->parts;
        $first = $parts->first() ?? throw new LogicException("Payment agreement {$agreement->id} has no parts.");

        return new self(
            details: [
                'for' => $agreement->saleName(),
                'gym' => $agreement->organization->name,
                'count' => $parts->count(),
                'total' => $parts->reduce(fn (Money $sum, $part): Money => $sum->add($part->amount), Money::zero($first->amount->currency))->format(),
                'first' => $first->amount->format(),
                'due_on' => $first->due_on->toDateString(),
            ],
            data: ['agreement_id' => (string) $agreement->id, ...self::saleOf($agreement)],
        );
    }

    /**
     * What is paid in parts, for the app to open: its id under the name the
     * other messages use.
     *
     * @return array<string, string>
     */
    public static function saleOf(PaymentAgreement $agreement): array
    {
        return array_map(strval(...), array_filter([
            'membership_id' => $agreement->membership_id,
            'training_pack_id' => $agreement->training_pack_id,
            'class_pass_id' => $agreement->class_pass_id,
        ], fn (?int $id): bool => $id !== null));
    }

    public function via(Member $member): array
    {
        $channels = parent::via($member);

        return $member->routeNotificationForPush()->isEmpty() ? [...$channels, SmsChannel::class] : $channels;
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, 'parts_agreed', $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return 'parts_agreed';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Payments;
    }
}
