<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

use App\Domains\Organizations\Models\Organization;

/**
 * What a gym uses, whatever its plan (ADR 0081): whether it has anything in
 * a feature, and how many members, branches and staff it has.
 */
interface GymUse
{
    /**
     * Whether the gym has records of the feature, so staff still need to see
     * and finish them once its plan no longer includes it.
     */
    public function hasRecordsOf(Feature $feature, Organization $gym): bool;

    public function countOf(Limit $limit, Organization $gym): int;
}
