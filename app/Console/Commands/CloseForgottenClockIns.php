<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shifts\Models\ClockIn;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Clocks out who forgot to (ADR 0079): at the end of their shift, two hours
 * after it, for a manager to check. Runs every quarter of an hour over the
 * gyms that aren't paused.
 */
class CloseForgottenClockIns extends Command
{
    use RunsForEachGym;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shifts:close-forgotten';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clock out staff who forgot to, at the end of their shift, for a manager to check';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $closed = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), fn (Organization $gym): int => ClockIn::query()->counted()->whereNull('clocked_out_at')->get()
            ->filter(fn (ClockIn $clockIn): bool => $clockIn->closeIfForgotten($now))
            ->count());

        $this->info("Closed {$closed} forgotten clock-ins.");

        return $this->outcome();
    }
}
