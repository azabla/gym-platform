<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Events;

use App\Domains\Organizations\Packages\Feature;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The gym's owners switched features off or on again (ADR 0082). Dispatched
 * after the transaction commits.
 */
final class GymFeaturesSwitched implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<Feature>  $features
     */
    public function __construct(public readonly int $organizationId, public readonly array $features) {}
}
