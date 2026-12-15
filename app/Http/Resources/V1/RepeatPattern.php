<?php

namespace App\Http\Resources\V1;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Memberships\Models\RepeatingOffer;

/**
 * When a repeating offer or announcement repeats, as the API shows it (ADR 0066).
 */
final class RepeatPattern
{
    /**
     * @return array{frequency: string, day: int, time: string, starts_on: string, ends_on: string|null, next_run_at: string|null}
     */
    public static function of(RepeatingOffer|RepeatingAnnouncement $repeat): array
    {
        return [
            'frequency' => $repeat->frequency,
            'day' => $repeat->day,
            'time' => $repeat->time,
            'starts_on' => $repeat->starts_on->toDateString(),
            'ends_on' => $repeat->ends_on?->toDateString(),
            'next_run_at' => $repeat->next_run_at?->toIso8601String(),
        ];
    }
}
