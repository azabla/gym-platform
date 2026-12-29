<?php

namespace App\Notifications;

use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Training\Models\TrainingPack;

/**
 * The member's training pack is nearly used up, used up, or ends in a few
 * days with sessions still to book, so they can buy more in the app
 * (ADR 0059).
 */
final class TrainingPackReminder extends MemberNotification implements SendableBySms
{
    private string $type = '';

    private bool $bySms = false;

    public static function runningLow(TrainingPack $pack): self
    {
        return self::make($pack, 'training_running_low', []);
    }

    public static function usedUp(TrainingPack $pack): self
    {
        return self::make($pack, 'training_used_up', []);
    }

    public static function ending(TrainingPack $pack, int $daysLeft, bool $bySms = false): self
    {
        $notification = self::make($pack, 'training_ending', [
            'ends_on' => $pack->ends_on->toDateString(),
            'count' => $daysLeft,
            'left' => $pack->sessionsLeftToBook(),
        ]);
        $notification->bySms = $bySms;

        return $notification;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function make(TrainingPack $pack, string $type, array $details): self
    {
        $notification = new self(
            details: [
                'package' => $pack->packageName(),
                'gym' => $pack->organization->name,
                ...$details,
            ],
            data: [
                'training_pack_id' => (string) $pack->id,
                'training_package_id' => (string) $pack->training_package_id,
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
        return NotificationTopic::Training;
    }
}
