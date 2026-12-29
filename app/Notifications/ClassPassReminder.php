<?php

namespace App\Notifications;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;

/**
 * The member's class pass is nearly used up, used up, or ends in a few days
 * with classes still to book, so they can buy another in the app (ADR 0059).
 */
final class ClassPassReminder extends MemberNotification implements SendableBySms
{
    private string $type = '';

    private bool $bySms = false;

    public static function runningLow(ClassPass $pass): self
    {
        return self::make($pass, 'class_pass_running_low', []);
    }

    public static function usedUp(ClassPass $pass): self
    {
        return self::make($pass, 'class_pass_used_up', []);
    }

    public static function ending(ClassPass $pass, int $daysLeft, bool $bySms = false): self
    {
        $notification = self::make($pass, 'class_pass_ending', [
            'ends_on' => $pass->ends_on->toDateString(),
            'count' => $daysLeft,
            'left' => $pass->classesLeftToBook(),
        ]);
        $notification->bySms = $bySms;

        return $notification;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function make(ClassPass $pass, string $type, array $details): self
    {
        $notification = new self(
            details: [
                'pass' => $pass->typeName(),
                'gym' => $pass->organization->name,
                ...$details,
            ],
            data: [
                'class_pass_id' => (string) $pass->id,
                'class_pass_type_id' => (string) $pass->class_pass_type_id,
            ],
        );
        $notification->type = $type;

        return $notification;
    }

    /**
     * That it ends goes by SMS too on one of the days, when the gym chose
     * one (ADR 0082).
     */
    public function via(Member $member): array
    {
        $channels = parent::via($member);

        return $this->bySms ? [...$channels, SmsChannel::class] : $channels;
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
        return NotificationTopic::Classes;
    }
}
