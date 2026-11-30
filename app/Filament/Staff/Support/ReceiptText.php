<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Billing\Models\Payment;
use App\Notifications\PaymentReceiptBySms;

/**
 * Texting a payment's receipt to the member (ADR 0050), from the payment's
 * page or when taking it: at most once a minute, noted on the payment.
 */
final class ReceiptText
{
    /**
     * @return bool whether it was sent
     */
    public static function send(Payment $payment): bool
    {
        if (! $payment->canTextReceipt()) {
            return false;
        }

        $member = $payment->membership->member;
        $member->notify(PaymentReceiptBySms::for($payment));
        $payment->markReceiptTexted();

        return true;
    }
}
