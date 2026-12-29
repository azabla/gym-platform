<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Organizations\Models\Branch;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymInvoicePayment;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What the platform earns from gyms, for its full admins (ADR 0083): what
 * was collected each month, and what a month is expected to bring by plan
 * and from extras. Months are Addis Ababa's.
 */
final class PlatformIncome
{
    public const TIMEZONE = 'Africa/Addis_Ababa';

    /**
     * The payments recorded on invoices in each of the last months, this one
     * last, by the day they were paid.
     *
     * @return list<array{month: CarbonImmutable, collected: Money}>
     */
    public function collectedByMonth(int $months = 12): array
    {
        $first = self::firstMonth($months);
        $rows = GymInvoicePayment::query()->acrossOrganizations()
            ->where('paid_on', '>=', $first->toDateString())
            ->groupByRaw("to_char(paid_on, 'YYYY-MM')")
            ->selectRaw("to_char(paid_on, 'YYYY-MM') AS month, SUM(amount_minor) AS collected")
            ->toBase()
            ->pluck('collected', 'month');

        return array_map(fn (int $month): array => [
            'month' => $first->addMonths($month),
            'collected' => Money::ofMinor((int) $rows->get($first->addMonths($month)->format('Y-m'), 0)),
        ], range(0, $months - 1));
    }

    /**
     * What a month brings when every gym pays: the plan's price with each
     * gym's branches and its discount for paying ahead, and the extras it is
     * charged for. Gyms on their trial, paused or closed bring nothing yet.
     *
     * @return array{plans: list<array{plan: string, gyms: int, amount: Money}>, extras: array{gyms: int, amount: Money}, total: Money}
     */
    public function expectedEachMonth(): array
    {
        $subscriptions = GymSubscription::query()->acrossOrganizations()
            ->with(['plan', 'organization'])
            ->whereHas('organization', fn ($gyms) => $gyms->whereNull('suspended_at')->whereNull('closed_at'))
            ->get()
            ->reject(fn (GymSubscription $subscription): bool => $subscription->isOnTrial($subscription->organization->today()));
        $ids = $subscriptions->pluck('organization_id')->all();
        $branches = Branch::query()->acrossOrganizations()->whereIn('organization_id', $ids)
            ->groupBy('organization_id')
            ->selectRaw('organization_id, COUNT(*) AS branches')
            ->toBase()
            ->pluck('branches', 'organization_id');
        $extras = GymExtra::query()->acrossOrganizations()->whereIn('organization_id', $ids)
            ->where('monthly_price_minor', '>', 0)
            ->get()
            ->groupBy('organization_id');

        $plans = [];
        $fromExtras = ['gyms' => 0, 'amount' => Money::zero()];
        $total = Money::zero();

        foreach ($subscriptions as $subscription) {
            $charge = $subscription->charge((int) $branches->get($subscription->organization_id, 1));
            $amount = $charge->perMonth->subtract($charge->perMonth->percentage($charge->discountPercent * 100));
            $plan = $plans[$subscription->platform_plan_id] ?? ['plan' => $subscription->plan->name, 'gyms' => 0, 'amount' => Money::zero()];
            $plans[$subscription->platform_plan_id] = ['plan' => $plan['plan'], 'gyms' => $plan['gyms'] + 1, 'amount' => $plan['amount']->add($amount)];
            $total = $total->add($amount);

            $today = $subscription->organization->today();
            $charged = $extras->get($subscription->organization_id, collect())
                ->filter(fn (GymExtra $extra): bool => $extra->isRunningOn($today) && ! $extra->isInPlan($subscription->plan));

            foreach ($charged as $extra) {
                $fromExtras['amount'] = $fromExtras['amount']->add($extra->monthly_price);
                $total = $total->add($extra->monthly_price);
            }

            $fromExtras['gyms'] += $charged->isEmpty() ? 0 : 1;
        }

        usort($plans, fn (array $one, array $other): int => $other['amount']->minor <=> $one['amount']->minor);

        return ['plans' => $plans, 'extras' => $fromExtras, 'total' => $total];
    }

    /**
     * The first day of the earliest of the last months, this one included.
     */
    public static function firstMonth(int $months): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(self::TIMEZONE)->startOfMonth()->toDateString())->subMonths($months - 1);
    }
}
