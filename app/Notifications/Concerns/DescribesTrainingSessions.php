<?php

namespace App\Notifications\Concerns;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Models\TrainingSession;

/**
 * What a message about a training session says (ADR 0052): who with, the day
 * and time where the gym is, and the gym; and what the app opens.
 */
trait DescribesTrainingSessions
{
    /**
     * @return array{member: string, trainer: string, session_on: string, at: string, gym: string}
     */
    private static function detailsOf(TrainingSession $session): array
    {
        $gym = Organization::query()->findOrFail($session->organization_id);
        $local = $session->starts_at->setTimezone($gym->timezone);

        return [
            'member' => (string) $session->member?->full_name,
            'trainer' => (string) $session->trainer?->user?->name,
            'session_on' => $local->toDateString(),
            'at' => $local->format('H:i'),
            'gym' => $gym->name,
        ];
    }

    /**
     * @return array{training_pack_id: string, training_session_id: string}
     */
    private static function dataOf(TrainingSession $session): array
    {
        return [
            'training_pack_id' => (string) $session->training_pack_id,
            'training_session_id' => (string) $session->id,
        ];
    }
}
