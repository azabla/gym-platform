<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Sms;

use App\Domains\Notifications\Sms\Exceptions\SmsNotSent;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Throwable;

/**
 * A notification channel that sends by SMS, through the configured SmsSender.
 * The phone comes from the notifiable's "sms" route: Notification::route('sms',
 * $phone) for anyone, or routeNotificationForSms() on a notifiable model.
 */
final class SmsChannel
{
    public function __construct(private SmsSender $smsSender, private SmsAllowance $allowance) {}

    /**
     * Send the notification's text to the phone it is routed to, if any, and
     * count it for the platform's health (ADR 0083) and on the gym it is for,
     * which may be out of SMS: then it isn't sent, now or later (ADR 0084).
     *
     * @throws SmsNotSent
     */
    public function send(object $notifiable, SendableBySms $notification): void
    {
        $to = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('sms', $notification)
            : null;

        if ($to === null) {
            return;
        }

        $phone = $to instanceof PhoneNumber ? $to : PhoneNumber::of((string) $to);
        $text = $notification->toSms($notifiable);
        $parts = SmsParts::of($text);

        if (! $this->allowance->take($notifiable, $notification, $parts)) {
            return;
        }

        try {
            $this->smsSender->send($phone, $text);
        } catch (Throwable $failure) {
            SmsCounts::failed();
            $this->allowance->giveBack($notifiable, $notification, $parts);

            throw $failure;
        }

        SmsCounts::sent();
    }
}
