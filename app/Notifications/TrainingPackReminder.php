<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\NotificationTopic;
use App\Domains\Training\Models\TrainingPack;

/**
 * The member's training pack is nearly used up, used up, or ends in a few
 * days with sessions still to book, so they can buy more in the app
 * (ADR 0059).
 */
final class TrainingPackReminder extends MemberNotification
{
    private string $type = '';

    public static function runningLow(TrainingPack $pack): self
    {
        return self::make($pack, 'training_running_low', []);
    }

    public static function usedUp(TrainingPack $pack): self
    {
        return self::make($pack, 'training_used_up', []);
    }

    public static function ending(TrainingPack $pack, int $daysLeft): self
    {
        return self::make($pack, 'training_ending', [
            'ends_on' => $pack->ends_on->toDateString(),
            'count' => $daysLeft,
            'left' => $pack->sessionsLeftToBook(),
        ]);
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

    public function databaseType(object $notifiable): string
    {
        return $this->type;
    }

    protected function topic(): NotificationTopic
    {
        return NotificationTopic::Training;
    }
}
