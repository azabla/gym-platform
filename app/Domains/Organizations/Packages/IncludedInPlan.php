<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * What a gym's platform plan gives it (ADR 0081). PlatformBilling answers
 * it; every other domain asks through Packages, and none of them knows how
 * the platform bills gyms.
 */
interface IncludedInPlan
{
    /**
     * What the gym has on its own today.
     */
    public function packageOf(Organization $gym): GymPackage;

    /**
     * The last day the gym had a feature it doesn't have now.
     */
    public function lastDayOf(Feature $feature, Organization $gym): ?CarbonImmutable;
}
