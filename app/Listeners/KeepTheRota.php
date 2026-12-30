<?php

namespace App\Listeners;

use App\Domains\Organizations\Events\BranchClosureScheduled;
use App\Domains\Organizations\Events\BranchClosureTakenBack;
use App\Domains\Organizations\Events\GymFeaturesSwitched;
use App\Domains\Organizations\Events\GymResumed;
use App\Domains\Organizations\Events\StaffChanged;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Rota;
use App\Domains\Training\Events\TrainerHoursSet;
use App\Domains\Training\Events\TrainerTimeOffAdded;
use App\Domains\Training\Events\TrainerTimeOffRemoved;
use Carbon\CarbonImmutable;

/**
 * Shifts follow what they are made from (ADR 0079): a trainer's hours and
 * time off, the days a branch is closed, and who works at the gym, as what
 * and where. Those only announce what changed; the rota is made again here.
 * The daily shifts:make-ahead would do it by the next morning anyway.
 */
final class KeepTheRota
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handleTrainerHoursSet(TrainerHoursSet $event): void
    {
        $this->makeFor($event->trainer);
    }

    public function handleTrainerTimeOffAdded(TrainerTimeOffAdded $event): void
    {
        $this->atTheGym($event->timeOff->organization_id, function () use ($event): void {
            $timeOff = $event->timeOff;
            $trainer = $timeOff->trainer()->firstOrFail();
            LeaveDay::follow($trainer, $timeOff->starts_on, $timeOff->ends_on, Rota::minutesPlanned($trainer, $timeOff->starts_on, $timeOff->ends_on));
            Rota::make($trainer, CarbonImmutable::now());
        });
    }

    public function handleTrainerTimeOffRemoved(TrainerTimeOffRemoved $event): void
    {
        $this->atTheGym($event->trainer->organization_id, function () use ($event): void {
            LeaveDay::follow($event->trainer, $event->startsOn, $event->endsOn, []);
            Rota::make($event->trainer, CarbonImmutable::now());
        });
    }

    public function handleBranchClosureScheduled(BranchClosureScheduled $event): void
    {
        $this->atTheGym($event->organizationId, function () use ($event): void {
            $branchIds = BranchClosure::query()->whereKey($event->closureIds)->pluck('branch_id')->map(fn (mixed $id): int => (int) $id)->all();
            $this->makeAt(array_values($branchIds));
        });
    }

    public function handleBranchClosureTakenBack(BranchClosureTakenBack $event): void
    {
        $this->atTheGym($event->organizationId, fn () => $this->makeAt([$event->branchId]));
    }

    /**
     * Someone archived has no shifts to come, and is clocked out if they were
     * in, for a manager to check.
     */
    public function handleStaffChanged(StaffChanged $event): void
    {
        $this->atTheGym($event->staff->organization_id, function () use ($event): void {
            $now = CarbonImmutable::now();
            Rota::make($event->staff, $now);

            if ($event->staff->trashed()) {
                ClockIn::openOf($event->staff)?->closeForThem($now, $now);
            }
        });
    }

    /**
     * No shifts were made while the gym was paused.
     */
    public function handleGymResumed(GymResumed $event): void
    {
        $this->atTheGym((int) $event->gym->getKey(), fn () => $this->makeAt(null));
    }

    /**
     * Shifts to come leave the rota when the gym's owners switch shifts off,
     * and are made again when they switch them on (ADR 0082).
     */
    public function handleGymFeaturesSwitched(GymFeaturesSwitched $event): void
    {
        if (in_array(Feature::Shifts, $event->features, true)) {
            $this->atTheGym($event->organizationId, fn () => $this->makeAt(null));
        }
    }

    private function makeFor(Staff $staff): void
    {
        $this->atTheGym($staff->organization_id, fn (): int => Rota::make($staff, CarbonImmutable::now()));
    }

    /**
     * @param  list<int>|null  $branchIds  all of them when null
     */
    private function makeAt(?array $branchIds): void
    {
        foreach (Staff::query()->atAnyOfBranches($branchIds)->get() as $staff) {
            Rota::make($staff, CarbonImmutable::now());
        }
    }

    private function atTheGym(int $organizationId, callable $callback): void
    {
        $this->currentOrganization->run(Organization::query()->findOrFail($organizationId), $callback(...));
    }
}
