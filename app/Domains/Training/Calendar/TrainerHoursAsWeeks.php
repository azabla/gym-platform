<?php

declare(strict_types=1);

namespace App\Domains\Training\Calendar;

use App\Domains\Organizations\Trainers\TrainerWeeks;
use App\Domains\Training\Models\TrainerHour;

/**
 * Tells the rota (ADR 0079) of the hours set for each trainer (ADR 0054).
 */
final class TrainerHoursAsWeeks implements TrainerWeeks
{
    public function weekOf(int $trainerStaffId): array
    {
        return array_values(TrainerHour::query()
            ->where('trainer_staff_id', $trainerStaffId)
            ->orderBy('weekday')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (TrainerHour $hour): array => [
                'weekday' => $hour->weekday,
                'branch_id' => (int) $hour->branch_id,
                'starts_at' => $hour->starts_at,
                'ends_at' => $hour->ends_at,
            ])
            ->all());
    }
}
