<?php

declare(strict_types=1);

namespace App\Domains\Classes\Visits;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Memberships\Visits\VisitDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The days a visit pack was used or held by group classes (ADR 0063): a
 * class booked through the plan (not with a class pass) uses its day once
 * marked came or no-show, and holds it while only booked. A member has one
 * membership on a day, so the class's day finds it. Cancelled classes and
 * cancelled or waiting places count for nothing, nor does a booked class
 * left unmarked once it is over.
 */
final class ClassesAsVisits implements VisitDays
{
    public function usedDays(string $timezone, array $membershipIds): array
    {
        return $this->daysOf($timezone, $membershipIds, [ClassBookingStatus::Attended->value, ClassBookingStatus::NoShow->value]);
    }

    public function heldDays(string $timezone, array $membershipIds): array
    {
        return $this->daysOf($timezone, $membershipIds, [ClassBookingStatus::Booked->value], heldOnly: true);
    }

    /**
     * @param  list<int>  $membershipIds
     * @param  list<string>  $statuses
     * @param  bool  $heldOnly  only classes not over yet: one left unmarked holds nothing once it ends
     * @return array<int, list<string>>
     */
    private function daysOf(string $timezone, array $membershipIds, array $statuses, bool $heldOnly = false): array
    {
        if ($membershipIds === []) {
            return [];
        }

        $days = [];

        foreach (DB::table('class_bookings')
            ->join('group_classes', 'group_classes.id', '=', 'class_bookings.group_class_id')
            ->join('memberships', function ($join) use ($timezone, $membershipIds): void {
                $join->on('memberships.member_id', '=', 'class_bookings.member_id')
                    ->whereIn('memberships.id', $membershipIds)
                    ->whereRaw('(group_classes.starts_at AT TIME ZONE ?)::date BETWEEN memberships.starts_on AND memberships.ends_on', [$timezone]);
            })
            ->whereNull('class_bookings.class_pass_id')
            ->whereIn('class_bookings.status', $statuses)
            ->whereNull('group_classes.cancelled_at')
            ->when($heldOnly, fn ($query) => $query->whereRaw('group_classes.starts_at + make_interval(mins => group_classes.minutes) > ?', [CarbonImmutable::now()->utc()]))
            ->selectRaw('DISTINCT memberships.id AS membership_id, ((group_classes.starts_at AT TIME ZONE ?)::date)::text AS day', [$timezone])
            ->get() as $row) {
            $days[(int) $row->membership_id][] = (string) $row->day;
        }

        return $days;
    }
}
