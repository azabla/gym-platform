<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Sms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How many SMS went out and how many failed each day, for the platform's
 * health (ADR 0083). Counts only: no phone and no text is kept. An SMS that
 * is tried again counts as failed each time it fails.
 */
final class SmsCounts
{
    public const TIMEZONE = 'Africa/Addis_Ababa';

    public static function sent(): void
    {
        self::add('sent');
    }

    public static function failed(): void
    {
        self::add('failed');
    }

    /**
     * The last days, today last.
     *
     * @return list<array{day: CarbonImmutable, sent: int, failed: int}>
     */
    public static function ofLast(int $days): array
    {
        $first = CarbonImmutable::parse(CarbonImmutable::now(self::TIMEZONE)->toDateString())->subDays($days - 1);
        $rows = DB::table('sms_counts')->where('day', '>=', $first->toDateString())->get()->keyBy('day');

        return array_map(function (int $day) use ($first, $rows): array {
            $date = $first->addDays($day);
            $row = $rows->get($date->toDateString());

            return ['day' => $date, 'sent' => (int) ($row->sent ?? 0), 'failed' => (int) ($row->failed ?? 0)];
        }, range(0, $days - 1));
    }

    /**
     * How many went out and failed in the last hour, to within five minutes.
     *
     * @return array{sent: int, failed: int}
     */
    public static function ofTheLastHour(): array
    {
        $row = DB::table('sms_recent_counts')
            ->where('since', '>', CarbonImmutable::now()->subHour())
            ->selectRaw('COALESCE(SUM(sent), 0) AS sent, COALESCE(SUM(failed), 0) AS failed')
            ->first();

        return ['sent' => (int) ($row->sent ?? 0), 'failed' => (int) ($row->failed ?? 0)];
    }

    /**
     * Delete the counts of five minutes after two days; the day's are kept.
     */
    public static function forgetOldHours(): void
    {
        DB::table('sms_recent_counts')->where('since', '<', CarbonImmutable::now()->subDays(2))->delete();
    }

    /**
     * Counting never stops an SMS, nor has one sent twice: when it fails, it
     * is only reported.
     *
     * @param  'sent'|'failed'  $outcome
     */
    private static function add(string $outcome): void
    {
        rescue(fn () => DB::table('sms_counts')->upsert(
            [['day' => CarbonImmutable::now(self::TIMEZONE)->toDateString(), $outcome => 1]],
            ['day'],
            [$outcome => DB::raw("sms_counts.{$outcome} + 1")],
        ));

        $now = CarbonImmutable::now();
        rescue(fn () => DB::table('sms_recent_counts')->upsert(
            [['since' => $now->startOfMinute()->subMinutes($now->minute % 5), $outcome => 1]],
            ['since'],
            [$outcome => DB::raw("sms_recent_counts.{$outcome} + 1")],
        ));
    }
}
