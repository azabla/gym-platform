<?php

namespace App\Notifications;

use App\Domains\Billing\Models\Payment;
use App\Domains\Notifications\Enums\StaffNotificationTopic;

/**
 * A member paid online, through Chapa: a payment link paid, or a plan or training bought
 * in the app (ADR 0009, ADR 0013 and ADR 0027). It opens the payment.
 */
final class OnlinePaymentReceived extends StaffNotification
{
    public static function for(Payment $payment): self
    {
        return new self(
            details: [
                'member' => (string) $payment->member?->full_name,
                'amount' => $payment->amount->format(),
                'plan' => $payment->paidForName(),
                'receipt' => $payment->receipt_number,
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
        return 'staff_online_payment';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::OnlinePayments;
    }
}
