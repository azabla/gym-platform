<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\GymPackage;
use App\Domains\Organizations\Packages\IncludedInPlan;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a gym has from its subscription (ADR 0081): everything while it isn't
 * billed or is on its trial (but SMS, which a trial has its plan's number
 * of), and then what its plan includes, together with
 * the plan each invoice covering today was issued on, and the extras the
 * platform gave it (ADR 0083). So a bigger plan's features open at once, and
 * a smaller one's gym keeps the rest until the end of the time it was
 * invoiced for.
 */
final class PackageOfSubscription implements IncludedInPlan
{
    public function packageOf(Organization $gym): GymPackage
    {
        return $this->packagesOf([$gym])[(int) $gym->getKey()];
    }

    /**
     * What each of the gyms has, by its id, looked up together.
     *
     * @param  iterable<Organization>  $gyms
     * @return array<int, GymPackage>
     */
    public function packagesOf(iterable $gyms): array
    {
        $byId = collect($gyms)->keyBy(fn (Organization $gym): int => (int) $gym->getKey());
        $ids = $byId->keys()->all();
        $subscriptions = GymSubscription::query()->acrossOrganizations()->whereIn('organization_id', $ids)->with('plan')->get()->keyBy('organization_id');
        $invoices = $subscriptions->isEmpty() ? new Collection : $this->invoicesOf($ids);
        $extras = $subscriptions->isEmpty() ? new Collection : $this->extrasOf($ids);

        return $byId->map(fn (Organization $gym, int $id): GymPackage => $this->build($gym, $subscriptions->get($id), $invoices->where('organization_id', $id), $extras->where('organization_id', $id)))->all();
    }

    /**
     * @param  Collection<int, GymInvoice>  $invoices
     * @param  Collection<int, GymExtra>  $extras
     */
    private function build(Organization $gym, ?GymSubscription $subscription, Collection $invoices, Collection $extras): GymPackage
    {
        if ($subscription === null) {
            return GymPackage::everything();
        }

        $today = $gym->today();
        $plan = $subscription->plan;
        $invoices = $invoices->filter(fn (GymInvoice $invoice): bool => $invoice->period_ends_on->greaterThanOrEqualTo($today));
        $extras = $extras->filter(fn (GymExtra $extra): bool => $extra->isRunningOn($today));
        $given = Feature::listOf($extras->map(fn (GymExtra $extra): ?Feature => $extra->feature)->filter());
        $withoutEnd = Feature::listOf($extras->filter(fn (GymExtra $extra): bool => $extra->ends_on === null)->map(fn (GymExtra $extra): ?Feature => $extra->feature)->filter());
        $trialEndsOn = $subscription->isOnTrial($today) ? $subscription->trial_ends_on : null;
        $endsOn = [];

        foreach (Feature::cases() as $feature) {
            $end = in_array($feature, [...$plan->features(), ...$withoutEnd], true)
                ? null
                : $this->lastOf($this->lastOf($trialEndsOn, $this->lastInvoicedDayOf($feature, $invoices)), $this->lastExtraDayOf($feature, $extras));

            if ($end !== null) {
                $endsOn[$feature->value] = $end;
            }
        }

        if ($trialEndsOn !== null) {
            // Each SMS costs the platform, so its plan's number of them counts from the first day (ADR 0084).
            $sms = array_intersect_key($this->limitsOf([$plan], $extras), [Limit::Sms->value => true]);

            return new GymPackage($plan->name, Feature::cases(), $sms, $endsOn, $trialEndsOn);
        }

        /** @var list<PlatformPlan> $plans */
        $plans = [$plan, ...$invoices->filter(fn (GymInvoice $invoice): bool => $invoice->period_starts_on->lessThanOrEqualTo($today))
            ->map(fn (GymInvoice $invoice): ?PlatformPlan => $invoice->plan)
            ->filter()
            ->all()];
        $features = Feature::listOf(array_merge($given, ...array_map(fn (PlatformPlan $each): array => $each->features(), $plans)));

        return new GymPackage(
            $plan->name,
            $features,
            $this->limitsOf($plans, $extras),
            array_filter($endsOn, fn (string $feature): bool => in_array(Feature::from($feature), $features, true), ARRAY_FILTER_USE_KEY),
        );
    }

    public function lastDayOf(Feature $feature, Organization $gym): ?CarbonImmutable
    {
        $subscription = GymSubscription::of($gym);

        if ($subscription === null) {
            return null;
        }

        // Before it was billed it had everything.
        $billedOn = CarbonImmutable::parse(CarbonImmutable::parse($subscription->created_at)->setTimezone($gym->timezone)->toDateString());

        $id = (int) $gym->getKey();
        $last = $this->lastOf($this->lastOf($billedOn, $subscription->trial_ends_on), $this->lastInvoicedDayOf($feature, $this->invoicesOf([$id])));

        return $this->lastOf($last, $this->lastExtraDayOf($feature, $this->extrasOf([$id])));
    }

    /**
     * The highest of each limit the plans set, and the extras on top; a plan
     * without it leaves none.
     *
     * @param  list<PlatformPlan>  $plans
     * @param  Collection<int, GymExtra>  $extras
     * @return array<string, int>
     */
    private function limitsOf(array $plans, Collection $extras): array
    {
        $limits = [];

        foreach (Limit::cases() as $limit) {
            $each = array_map(fn (PlatformPlan $plan): ?int => $plan->limitOf($limit), $plans);

            if (! in_array(null, $each, true)) {
                $limits[$limit->value] = (int) max($each) + (int) $extras->filter(fn (GymExtra $extra): bool => $extra->limit === $limit)->sum('how_many');
            }
        }

        return $limits;
    }

    /**
     * The last day an invoice on a plan with the feature covers.
     *
     * @param  Collection<int, GymInvoice>  $invoices
     */
    private function lastInvoicedDayOf(Feature $feature, Collection $invoices): ?CarbonImmutable
    {
        $last = null;

        foreach ($invoices as $invoice) {
            if ($invoice->plan !== null && in_array($feature, $invoice->plan->features(), true)) {
                $last = $this->lastOf($last, $invoice->period_ends_on);
            }
        }

        return $last;
    }

    /**
     * The last day of the extras that give the feature; one that never ran
     * has none.
     *
     * @param  Collection<int, GymExtra>  $extras
     */
    private function lastExtraDayOf(Feature $feature, Collection $extras): ?CarbonImmutable
    {
        $last = null;

        foreach ($extras as $extra) {
            if ($extra->feature === $feature && $extra->ends_on !== null && $extra->ends_on->greaterThanOrEqualTo($extra->starts_on)) {
                $last = $this->lastOf($last, $extra->ends_on);
            }
        }

        return $last;
    }

    private function lastOf(?CarbonImmutable $one, ?CarbonImmutable $other): ?CarbonImmutable
    {
        return match (true) {
            $one === null => $other,
            $other === null => $one,
            default => $one->max($other),
        };
    }

    /**
     * @param  list<int>  $gymIds
     * @return Collection<int, GymInvoice>
     */
    private function invoicesOf(array $gymIds): Collection
    {
        return GymInvoice::query()->acrossOrganizations()
            ->whereIn('organization_id', $gymIds)
            ->whereNull('voided_at')
            ->whereNotNull('platform_plan_id')
            ->with('plan')
            ->get();
    }

    /**
     * @param  list<int>  $gymIds
     * @return Collection<int, GymExtra>
     */
    private function extrasOf(array $gymIds): Collection
    {
        return GymExtra::query()->acrossOrganizations()->whereIn('organization_id', $gymIds)->get();
    }
}
