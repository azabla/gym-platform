<?php

namespace App\Listeners;

use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Events\GymResumed;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Notifications\MembershipExtendedForPause;

/**
 * Members don't lose the days their gym was paused (ADR 0048): once it is
 * resumed, every membership the pause fell within is extended by the paused
 * days in it, and its member is told the new end date. Organizations only
 * announces the resume; Memberships does the extending.
 */
final class ExtendMembershipsForThePause
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handle(GymResumed $event): void
    {
        $this->currentOrganization->run($event->gym, function () use ($event): void {
            $memberIds = Membership::query()
                ->notCancelled()
                ->overlapping($event->firstPausedDay, $event->lastPausedDay)
                ->distinct()
                ->pluck('member_id');

            foreach ($memberIds as $memberId) {
                $this->extendTheMembersMemberships((int) $memberId, $event);
            }
        });
    }

    /**
     * Oldest first, each read afresh: extending one moves those queued after
     * it out of the pause.
     */
    private function extendTheMembersMemberships(int $memberId, GymResumed $event): void
    {
        $ids = Membership::query()->where('member_id', $memberId)->notCancelled()->orderBy('starts_on')->pluck('id');

        foreach ($ids as $id) {
            $membership = Membership::query()->findOrFail($id);
            $days = $membership->extendForPause($event->firstPausedDay, $event->lastPausedDay);

            if ($days > 0) {
                $membership->member->notify(MembershipExtendedForPause::for($membership, $days));
            }
        }
    }
}
