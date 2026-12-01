<?php

declare(strict_types=1);

namespace App\Domains\Attendance\Access;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Memberships\Visits\VisitDays;
use Carbon\CarbonImmutable;

/**
 * The days a membership was let in at the door, for counting the visits of
 * visit packs (ADR 0016, 0063). Check-ins that were turned away never use a
 * visit, and a check-in holds nothing ahead.
 */
final class CheckInsAsVisits implements VisitDays
{
    public function usedDays(string $timezone, array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        $days = [];

        foreach (CheckIn::query()
            ->whereIn('membership_id', $membershipIds)
            ->where('result', CheckInResult::Allowed)
            ->selectRaw('DISTINCT membership_id, ((checked_in_at AT TIME ZONE ?)::date)::text AS day', [$timezone])
            ->toBase()
            ->get() as $row) {
            $days[(int) $row->membership_id][] = (string) $row->day;
        }

        return $days;
    }

    public function heldDays(string $timezone, array $membershipIds): array
    {
        return [];
    }

    /**
     * Whether the allowed check-in is the membership's first of its day at
     * the door, where the gym is.
     */
    public function isFirstOfItsDay(CheckIn $checkIn, string $timezone): bool
    {
        $startOfDay = CarbonImmutable::parse($checkIn->checked_in_at->setTimezone($timezone)->toDateString(), $timezone);

        return ! CheckIn::query()
            ->where('membership_id', $checkIn->membership_id)
            ->where('result', CheckInResult::Allowed)
            ->whereKeyNot($checkIn->id)
            ->where('checked_in_at', '>=', $startOfDay->utc())
            ->where('checked_in_at', '<=', $checkIn->checked_in_at)
            ->exists();
    }
}
