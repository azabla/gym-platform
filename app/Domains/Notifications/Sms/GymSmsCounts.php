<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Sms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How many SMS each gym sent in a month, and how many were held at its limit
 * (ADR 0084). Counts only, by the gym's id and the first day of the month
 * where it is.
 */
final class GymSmsCounts
{
    /**
     * Count so many SMS as sent when that stays within the most, all in one
     * statement, so two texts at once can't both take the last one.
     *
     * @param  int|null  $most  null for no limit
     */
    public static function take(int $gymId, CarbonImmutable $month, int $parts, ?int $most): bool
    {
        if ($most !== null && $parts > $most) {
            return false;
        }

        return DB::select(
            'INSERT INTO gym_sms_counts (organization_id, month, sent) VALUES (?, ?, ?)
            ON CONFLICT (organization_id, month) DO UPDATE SET sent = gym_sms_counts.sent + EXCLUDED.sent'
            .($most === null ? '' : ' WHERE gym_sms_counts.sent + EXCLUDED.sent <= '.$most).' RETURNING sent',
            [$gymId, $month->toDateString(), $parts],
        ) !== [];
    }

    public static function giveBack(int $gymId, CarbonImmutable $month, int $parts): void
    {
        DB::table('gym_sms_counts')
            ->where('organization_id', $gymId)
            ->where('month', $month->toDateString())
            ->update(['sent' => DB::raw("GREATEST(sent - {$parts}, 0)")]);
    }

    public static function held(int $gymId, CarbonImmutable $month, int $parts): void
    {
        DB::table('gym_sms_counts')->upsert(
            [['organization_id' => $gymId, 'month' => $month->toDateString(), 'held' => $parts]],
            ['organization_id', 'month'],
            ['held' => DB::raw('gym_sms_counts.held + EXCLUDED.held')],
        );
    }

    /**
     * What each gym sent and had held in its month, by gym id.
     *
     * @param  array<int, CarbonImmutable>  $months  the month to look at, by gym id
     * @return array<int, array{sent: int, held: int}>
     */
    public static function of(array $months): array
    {
        $days = array_map(fn (CarbonImmutable $month): string => $month->toDateString(), $months);
        $rows = DB::table('gym_sms_counts')
            ->whereIn('organization_id', array_keys($months))
            ->whereIn('month', array_unique($days))
            ->get();
        $counts = array_map(fn (): array => ['sent' => 0, 'held' => 0], $months);

        foreach ($rows as $row) {
            if ($days[(int) $row->organization_id] === (string) $row->month) {
                $counts[(int) $row->organization_id] = ['sent' => (int) $row->sent, 'held' => (int) $row->held];
            }
        }

        return $counts;
    }
}
