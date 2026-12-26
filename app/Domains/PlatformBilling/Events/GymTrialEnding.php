<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Events;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\PlatformBilling\Models\GymSubscription;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A gym's free trial, which has everything, ends in a few days, and its plan
 * lacks some of it or allows less than the gym has (ADR 0081).
 */
final class GymTrialEnding implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<Feature>  $lacks  what the plan doesn't include
     * @param  array<string, array{now: int, most: int}>  $over  by Limit value, what the gym has more of than the plan allows
     */
    public function __construct(
        public readonly GymSubscription $subscription,
        public readonly array $lacks,
        public readonly array $over,
    ) {}
}
