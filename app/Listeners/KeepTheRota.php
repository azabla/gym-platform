<?php

namespace App\Listeners;

use App\Domains\Organizations\Events\BranchClosureScheduled;
use App\Domains\Organizations\Events\BranchClosureTakenBack;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Rota;
use App\Domains\Training\Events\TrainerHoursSet;
use App\Domains\Training\Events\TrainerTimeOffAdded;
use App\Domains\Training\Events\TrainerTimeOffRemoved;
use Carbon\CarbonImmutable;

/**
 * Shifts follow what they are made from (ADR 0079): a trainer's hours and
 * time off, and the days a branch is closed. Those only announce what
 * changed; the rota is made again here. The daily shifts:make-ahead would do
 * it by the next morning anyway.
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
        $this->atTheGym($event->timeOff->organization_id, fn (): int => Rota::make($event->timeOff->trainer()->firstOrFail(), CarbonImmutable::now()));
    }

    public function handleTrainerTimeOffRemoved(TrainerTimeOffRemoved $event): void
    {
        $this->makeFor($event->trainer);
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

    private function makeFor(Staff $staff): void
    {
        $this->atTheGym($staff->organization_id, fn (): int => Rota::make($staff, CarbonImmutable::now()));
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function makeAt(array $branchIds): void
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
