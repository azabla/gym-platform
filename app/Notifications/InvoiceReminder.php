<?php

namespace App\Notifications;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Shared\Money\Money;

/**
 * An invoice the member still owes on is due in a few days, due today or
 * overdue (ADR 0072), with what is still owed, to pay at the desk or in the
 * app. Like the invoice itself, it goes by SMS to a member with no phone
 * signed in to the app.
 */
final class InvoiceReminder extends MemberNotification implements SendableBySms
{
    private string $type = '';

    public static function dueSoon(Invoice $invoice, Money $owed): self
    {
        return self::make($invoice, $owed, 'invoice_due_soon');
    }

    public static function dueToday(Invoice $invoice, Money $owed): self
    {
        return self::make($invoice, $owed, 'invoice_due_today');
    }

    public static function overdue(Invoice $invoice, Money $owed): self
    {
        return self::make($invoice, $owed, 'invoice_overdue');
    }

    private static function make(Invoice $invoice, Money $owed, string $type): self
    {
        $notification = new self(
            details: [
                'invoice' => $invoice->label(),
                'owed' => $owed->format(),
                'gym' => $invoice->organization->name,
                'due_on' => $invoice->due_on?->toDateString(),
            ],
            data: [
                'invoice_id' => (string) $invoice->id,
            ],
        );
        $notification->type = $type;

        return $notification;
    }

    public function via(Member $member): array
    {
        $channels = parent::via($member);

        return $member->routeNotificationForPush()->isEmpty() ? [...$channels, SmsChannel::class] : $channels;
    }

    public function toSms(object $notifiable): string
    {
        return MessageText::smsTo($notifiable, $this->type, $this->details);
    }

    public function databaseType(object $notifiable): string
    {
        return $this->type;
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Payments;
    }
}
