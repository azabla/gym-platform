<?php

namespace App\Listeners;

use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Events\TrainerTimeOffAdded;
use Carbon\CarbonImmutable;

/**
 * A trainer off for some days doesn't teach their classes then (ADR 0056):
 * the classes still run without them, and their branches' managers are asked
 * to put someone else on. Training only announces the time off; Classes takes
 * the trainer off.
 */
final class TakeTheTrainerOffTheirClasses
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handle(TrainerTimeOffAdded $event): void
    {
        $timeOff = $event->timeOff;

        $this->currentOrganization->run(
            Organization::query()->findOrFail($timeOff->organization_id),
            fn (): mixed => GroupClass::takeTheTrainerOff($timeOff->trainer_staff_id, $timeOff->starts_on, $timeOff->ends_on, CarbonImmutable::now()),
        );
    }
}
