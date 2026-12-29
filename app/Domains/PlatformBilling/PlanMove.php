<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use Carbon\CarbonImmutable;

/**
 * What a gym gains and loses by moving to a plan today (ADR 0081): features
 * it doesn't have open at once; those the plan lacks end after the gym's
 * trial or the time it was invoiced for. What it has as an extra (ADR 0083)
 * stays for as long as the extra does.
 */
final readonly class PlanMove
{
    /**
     * @param  list<Feature>  $opens  what the gym doesn't have today
     * @param  array<string, CarbonImmutable|null>  $ends  by Feature value, the last day of what it has today; null when that is at once
     */
    public function __construct(public array $opens, public array $ends) {}

    public static function of(Organization $gym, PlatformPlan $to): self
    {
        $packages = app(Packages::class);
        $package = $packages->inPlan($gym);
        $extras = GymExtra::runningAt($gym);
        $ends = [];

        foreach ($package->features as $feature) {
            $staysAsAnExtra = array_any($extras, fn (GymExtra $extra): bool => $extra->feature === $feature && $extra->ends_on === null);

            if (! $staysAsAnExtra && ! in_array($feature, $to->features(), true)) {
                $last = $packages->lastDayIfPlanWereWithout($feature, $gym);
                $ends[$feature->value] = $last === null || $last->lessThan($gym->today()) ? null : $last;
            }
        }

        return new self(
            array_values(array_filter($to->features(), fn (Feature $feature): bool => ! $package->includes($feature))),
            $ends,
        );
    }

    /**
     * What ends together: each last day, null for at once, with its features.
     *
     * @return list<array{last_day: CarbonImmutable|null, features: list<Feature>}>
     */
    public function endings(): array
    {
        $endings = [];

        foreach ($this->ends as $feature => $lastDay) {
            $key = $lastDay?->toDateString() ?? '';
            $endings[$key] ??= ['last_day' => $lastDay, 'features' => []];
            $endings[$key]['features'][] = Feature::from($feature);
        }

        ksort($endings);

        return array_values($endings);
    }
}
