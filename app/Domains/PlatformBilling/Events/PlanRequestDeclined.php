<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Events;

use App\Domains\PlatformBilling\Models\PlanRequest;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The platform declined an owner's request for another plan (ADR 0081), once
 * the transaction commits. An accepted one announces GymPlanChanged.
 */
final class PlanRequestDeclined implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PlanRequest $request) {}
}
