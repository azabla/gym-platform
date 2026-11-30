<?php

namespace App\Notifications\Concerns;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Models\Organization;

/**
 * What a message about a group class says (ADR 0055): which class, the day
 * and time where the gym is, the branch and the gym; and what the app opens.
 */
trait DescribesClasses
{
    /**
     * @return array{class: string, branch: string, session_on: string, at: string, gym: string, reason: string}
     */
    private static function detailsOf(GroupClass $groupClass): array
    {
        $gym = Organization::query()->findOrFail($groupClass->organization_id);
        $local = $groupClass->starts_at->setTimezone($gym->timezone);

        return [
            'class' => (string) $groupClass->classType?->name,
            'branch' => (string) $groupClass->branch?->name,
            'session_on' => $local->toDateString(),
            'at' => $local->format('H:i'),
            'gym' => $gym->name,
            'reason' => (string) $groupClass->cancel_reason,
        ];
    }
}
