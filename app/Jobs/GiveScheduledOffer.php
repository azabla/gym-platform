<?php

namespace App\Jobs;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Gives a due offer to its members, at its gym. Giving claims the offer
 * first, so it goes once even if this job runs twice or the offer was
 * cancelled while it waited. See ADR 0064.
 */
class GiveScheduledOffer implements ShouldQueueAfterCommit
{
    use Queueable;

    public function __construct(public ScheduledOffer $scheduledOffer) {}

    public function handle(CurrentOrganization $currentOrganization): void
    {
        $offer = $this->scheduledOffer;

        // Paused since it was queued: it waits, and goes once the gym is resumed (ADR 0043).
        if ($offer->organization->isSuspended()) {
            return;
        }

        $currentOrganization->run($offer->organization, fn (): bool => $offer->give());
    }
}
