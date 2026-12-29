<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Dashboards\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Support\Facades\DB;

/**
 * Keeps when each scheduled command last ran well and last failed, so platform
 * admins see one that stopped (ADR 0083). A run skipped because the one before
 * is still going has no exit code, and isn't kept.
 */
final class KeepScheduledRuns
{
    public function handleScheduledTaskFinished(ScheduledTaskFinished $event): void
    {
        if ($event->task->exitCode === 0) {
            $this->keep(SystemHealth::nameOf($event->task), ['succeeded_at' => CarbonImmutable::now(), 'seconds' => $event->runtime]);
        }
    }

    public function handleScheduledTaskFailed(ScheduledTaskFailed $event): void
    {
        $this->keep(SystemHealth::nameOf($event->task), ['failed_at' => CarbonImmutable::now()]);
    }

    /**
     * Failing to keep a run is reported, and never stops the scheduler.
     *
     * @param  array<string, CarbonImmutable|float>  $run
     */
    private function keep(?string $command, array $run): void
    {
        if ($command !== null) {
            rescue(fn () => DB::table('scheduled_runs')->upsert([['command' => $command, 'created_at' => CarbonImmutable::now(), ...$run]], ['command'], array_keys($run)));
        }
    }
}
