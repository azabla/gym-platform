<?php

namespace App\Notifications;

use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;

/**
 * A payment's receipt, texted to the member when the desk asks (ADR 0050):
 * the receipt number, amount, plan and what is still owed. By SMS only, as
 * the inbox already has the payment.
 */
final class PaymentReceiptBySms extends MemberNotification implements SendableBySms
{
    public static function for(Payment $payment): self
    {
        $membership = $payment->membership;

        return new self(
            details: [
                'receipt' => (string) $payment->receipt_number,
                'amount' => $payment->amount->format(),
                'plan' => $membership->plan->name,
                'gym' => $membership->organization->name,
                'owed' => Payment::balanceOf($membership)->balanceDue->format(),
            ],
            data: [
                'payment_id' => (string) $payment->id,
            ],
        );
    }

    /**
     * @return list<string|class-string>
     */
    public function via(Member $member): array
    {
        return [SmsChannel::class];
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, 'payment_receipt', $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return 'payment_receipt';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Payments;
    }
}
