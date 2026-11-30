<?php

namespace App\Notifications;

use App\Domains\Billing\Models\Payment;
use App\Domains\Notifications\Enums\NotificationTopic;

/**
 * A payment towards the member's membership or training was recorded, at the
 * desk or through Chapa. It names the amount, the plan or training package
 * and the gym, never the payment's reference.
 */
final class PaymentSucceeded extends MemberNotification
{
    public static function for(Payment $payment): self
    {

        return new self(
            details: [
                'amount' => (string) $payment->amount,
                'plan' => $payment->paidForName(),
                'gym' => $payment->organization->name,
            ],
            data: [
                'payment_id' => (string) $payment->id,
                ...($payment->training_pack_id === null
                    ? ['membership_id' => (string) $payment->membership_id]
                    : ['training_pack_id' => (string) $payment->training_pack_id]),
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'payment_succeeded';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Payments;
    }
}
