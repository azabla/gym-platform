<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Whether gyms use the platform more or less than before, for its admins
 * (ADR 0083): members let in over the last 30 days against the 30 before,
 * and the gyms gone quiet. Counts only, never who came.
 */
final class GymsUse
{
    /** How many days a gym lets nobody in before it has gone quiet. */
    public const QUIET_DAYS = 14;

    /**
     * Each gym's check-ins of the last 30 days, today included, and of the
     * 30 days before, by gym id, where each gym is.
     *
     * @param  iterable<Organization>  $gyms
     * @return array<int, array{last_30_days: int, days_before: int}>
     */
    public function checkInsOf(iterable $gyms): array
    {
        $ids = [];
        $checkIns = [];

        foreach ($gyms as $gym) {
            $ids[] = (int) $gym->getKey();
            $checkIns[(int) $gym->getKey()] = ['last_30_days' => 0, 'days_before' => 0];
        }

        $now = CarbonImmutable::now()->utc();
        $daysAgo = "(TIMESTAMPTZ '{$now->format('Y-m-d H:i:s')}+00' AT TIME ZONE organizations.timezone)::date - (check_ins.checked_in_at AT TIME ZONE organizations.timezone)::date";
        $rows = CheckIn::query()->acrossOrganizations()
            ->join('organizations', 'organizations.id', '=', 'check_ins.organization_id')
            ->whereIn('check_ins.organization_id', $ids)
            ->where('check_ins.result', CheckInResult::Allowed)
            ->where('check_ins.checked_in_at', '>=', $now->subDays(61))
            ->groupBy('check_ins.organization_id')
            ->selectRaw("check_ins.organization_id, COUNT(*) FILTER (WHERE {$daysAgo} < 30) AS last_30_days, COUNT(*) FILTER (WHERE {$daysAgo} BETWEEN 30 AND 59) AS days_before")
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $checkIns[(int) $row->organization_id] = ['last_30_days' => (int) $row->last_30_days, 'days_before' => (int) $row->days_before];
        }

        return $checkIns;
    }

    /**
     * Limit a query of gyms to those gone quiet: open, not paused, there for
     * long enough, and nobody let in for so many days.
     *
     * @param  Builder<Organization>  $gyms
     * @return Builder<Organization>
     */
    public function whereGoneQuiet(Builder $gyms): Builder
    {
        $since = CarbonImmutable::now()->subDays(self::QUIET_DAYS);

        return $gyms->whereNull('organizations.suspended_at')
            ->where('organizations.created_at', '<', $since)
            ->whereNotExists(DB::table('check_ins')
                ->whereColumn('check_ins.organization_id', 'organizations.id')
                ->where('check_ins.result', CheckInResult::Allowed->value)
                ->where('check_ins.checked_in_at', '>=', $since));
    }
}
