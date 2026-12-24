<?php

namespace App\Listeners;

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Events\PlanChanged;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;

/**
 * The day a plan is changed belongs to the new one (ADR 0078), so check-ins
 * made that day before the change count on it: on a visit pack they use one
 * of its visits, and none of the old one's.
 */
final class CountTodaysVisitOnTheNewPlan
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handle(PlanChanged $event): void
    {
        $gym = Organization::query()->findOrFail($event->from->organization_id);

        $this->currentOrganization->run($gym, function () use ($event, $gym): void {
            CheckIn::query()
                ->where('membership_id', $event->from->id)
                ->where('checked_in_at', '>=', CarbonImmutable::parse($event->to->starts_on->toDateString(), $gym->timezone)->utc())
                ->update(['membership_id' => $event->to->id]);
        });
    }
}
