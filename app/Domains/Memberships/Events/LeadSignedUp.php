<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Events;

use App\Domains\Memberships\Models\Lead;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Someone signed up on the gym's public page, as a new lead or one the gym
 * already had (ADR 0075).
 */
final class LeadSignedUp implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Lead $lead) {}
}
