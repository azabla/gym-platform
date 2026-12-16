<?php

namespace App\Notifications;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;

/**
 * The gym raised an invoice to the member (ADR 0071): its number, total and
 * due date, to pay at the desk or in the app. It goes by SMS too to a member
 * with no phone signed in to the app, who would otherwise not know.
 */
final class InvoiceSent extends MemberNotification implements SendableBySms
{
    public static function for(Invoice $invoice): self
    {
        return new self(
            details: [
                'invoice' => $invoice->label(),
                'total' => $invoice->total->format(),
                'gym' => $invoice->organization->name,
                'due_on' => $invoice->due_on?->toDateString(),
            ],
            data: [
                'invoice_id' => (string) $invoice->id,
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
        return MessageText::smsTo($notifiable, 'invoice_raised', $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return 'invoice_raised';
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Payments;
    }
}
