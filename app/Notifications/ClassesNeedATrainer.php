<?php

namespace App\Notifications;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Support\Collection;

/**
 * Classes at the branch were left without their trainer, who is off (ADR
 * 0056), for a manager to put someone else on: whose, how many, and the
 * first. It opens the classes without a trainer.
 */
final class ClassesNeedATrainer extends StaffNotification
{
    /**
     * @param  Collection<int, GroupClass>  $classes  at one branch, earliest first
     */
    public static function for(Collection $classes, Staff $trainer): self
    {
        $first = $classes->firstOrFail();
        $gym = Organization::query()->findOrFail($first->organization_id);
        $local = $first->starts_at->setTimezone($gym->timezone);

        return new self(
            details: [
                'trainer' => (string) $trainer->user?->name,
                'count' => $classes->count(),
                'class' => (string) $first->classType?->name,
                'branch' => (string) $first->branch?->name,
                'session_on' => $local->toDateString(),
                'at' => $local->format('H:i'),
            ],
            data: [
                'group_class_id' => (string) $first->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_classes_need_a_trainer';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Classes;
    }
}
