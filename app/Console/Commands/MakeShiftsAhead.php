<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Makes everyone's shifts four weeks ahead from their week (ADR 0079), at the
 * gyms that aren't paused. Runs daily, and is safe to run again.
 */
class MakeShiftsAhead extends Command
{
    use RunsForEachGym;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shifts:make-ahead';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Make everyone\'s shifts four weeks ahead from their week';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $made = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), fn (Organization $gym): int => (int) Staff::query()->get()
            ->sum(fn (Staff $staff): int => Rota::make($staff, $now)));

        $this->info("Made {$made} shifts.");

        return $this->outcome();
    }
}
