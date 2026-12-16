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
                ...match (true) {
                    $payment->training_pack_id !== null => ['training_pack_id' => (string) $payment->training_pack_id],
                    $payment->class_pass_id !== null => ['class_pass_id' => (string) $payment->class_pass_id],
                    $payment->invoice_id !== null => ['invoice_id' => (string) $payment->invoice_id],
                    $payment->shop_sale_id !== null => ['shop_sale_id' => (string) $payment->shop_sale_id],
                    default => ['membership_id' => (string) $payment->membership_id],
                },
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
