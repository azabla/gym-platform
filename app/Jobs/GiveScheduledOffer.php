<?php

namespace App\Jobs;

use App\Audiences\AudienceMembers;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Gives a due offer to its members, at its gym. Giving claims the offer
 * first, so it goes once even if this job runs twice or the offer was
 * cancelled while it waited. See ADR 0064. An offer for an audience gets
 * the audience's members as they are now, at the scheduler's branches (ADR
 * 0065).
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

        $currentOrganization->run($offer->organization, function () use ($offer): bool {
            if ($offer->audience_id === null) {
                return $offer->give();
            }

            $audience = $offer->audience()->firstOrFail();
            $scheduledBy = Staff::query()->withTrashed()->findOrFail($offer->scheduled_by_staff_id);

            return $offer->give(AudienceMembers::of($audience, $scheduledBy)->orderBy('id')->get());
        });
    }
}
