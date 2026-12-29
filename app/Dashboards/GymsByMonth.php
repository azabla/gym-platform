<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Organizations\Enums\SuspensionCause;
use App\Domains\Organizations\Models\GymSuspension;
use App\Domains\Organizations\Models\Organization;
use App\Domains\PlatformBilling\Models\GymInvoicePayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gyms joining and leaving, month by month, for the platform's full admins
 * (ADR 0083): opened, moved from their trial to paying (their first payment
 * on an invoice), paused, and closed. Months are Addis Ababa's; a gym paused
 * twice in a month counts once, and one closed and reopened still counts.
 */
final class GymsByMonth
{
    /**
     * The last months, this one last.
     *
     * @return list<array{month: CarbonImmutable, opened: int, began_paying: int, paused: int, closed: int}>
     */
    public function of(int $months = 12): array
    {
        $first = PlatformIncome::firstMonth($months);
        $since = CarbonImmutable::parse($first->toDateString(), PlatformIncome::TIMEZONE)->utc();
        $monthOf = fn (string $column): string => sprintf("to_char(%s AT TIME ZONE '%s', 'YYYY-MM')", $column, PlatformIncome::TIMEZONE);

        $suspensions = fn (): Builder => GymSuspension::query()->acrossOrganizations()->where('suspended_at', '>=', $since)->toBase();
        $firstPayments = GymInvoicePayment::query()->acrossOrganizations()
            ->whereExists(fn (Builder $query) => $query->from('gym_subscriptions')
                ->whereColumn('gym_subscriptions.organization_id', 'gym_invoice_payments.organization_id')
                ->whereNotNull('trial_ends_on'))
            ->groupBy('organization_id')
            ->selectRaw('organization_id, MIN(paid_on) AS paid_on')
            ->toBase();

        $opened = $this->counts(Organization::query()->where('created_at', '>=', $since)->toBase(), $monthOf('created_at'));
        $beganPaying = $this->counts(DB::query()->fromSub($firstPayments, 'first_payments')->where('paid_on', '>=', $first->toDateString()), "to_char(paid_on, 'YYYY-MM')");
        $paused = $this->counts($suspensions()->where('cause', '<>', SuspensionCause::Closed->value), $monthOf('suspended_at'), 'COUNT(DISTINCT organization_id)');
        $closed = $this->counts($suspensions()->where('cause', SuspensionCause::Closed->value), $monthOf('suspended_at'), 'COUNT(DISTINCT organization_id)');

        return array_map(function (int $month) use ($first, $opened, $beganPaying, $paused, $closed): array {
            $day = $first->addMonths($month);
            $key = $day->format('Y-m');

            return [
                'month' => $day,
                'opened' => $opened[$key] ?? 0,
                'began_paying' => $beganPaying[$key] ?? 0,
                'paused' => $paused[$key] ?? 0,
                'closed' => $closed[$key] ?? 0,
            ];
        }, range(0, $months - 1));
    }

    /**
     * How many there are in each month, by "2026-12".
     *
     * @return array<string, int>
     */
    private function counts(Builder $query, string $month, string $count = 'COUNT(*)'): array
    {
        $counts = [];

        foreach ($query->groupByRaw($month)->selectRaw("{$month} AS month, {$count} AS gyms")->get() as $row) {
            $counts[(string) $row->month] = (int) $row->gyms;
        }

        return $counts;
    }
}
