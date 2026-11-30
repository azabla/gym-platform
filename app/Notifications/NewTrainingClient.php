<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Training\Models\TrainingPack;

/**
 * A member bought training with the trainer in the app (ADR 0053): who, which
 * package and from when. It opens the training.
 */
final class NewTrainingClient extends StaffNotification
{
    public static function for(TrainingPack $pack): self
    {
        return new self(
            details: [
                'member' => (string) $pack->member?->full_name,
                'package' => $pack->packageName(),
                'starts_on' => $pack->starts_on->toDateString(),
            ],
            data: [
                'training_pack_id' => (string) $pack->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_new_client';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Training;
    }
}
