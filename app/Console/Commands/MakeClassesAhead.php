<?php

namespace App\Console\Commands;

use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Puts each weekly class on the timetable two weeks ahead (ADR 0055), once
 * each, at the gyms that aren't paused. Runs daily, and is safe to run again.
 */
class MakeClassesAhead extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'classes:make-ahead';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Put each weekly class on the timetable two weeks ahead';

    public function handle(CurrentOrganization $currentOrganization): int
    {
        $now = CarbonImmutable::now();
        $made = 0;

        foreach (Organization::query()->active()->get() as $gym) {
            $made += $currentOrganization->run($gym, fn (): int => $this->makeAt($gym, $now));
        }

        $this->info("Made {$made} classes.");

        return self::SUCCESS;
    }

    /**
     * Once the gym's platform plan doesn't include classes, they are made
     * only until the last pass or membership sold for them ends (ADR 0081).
     */
    private function makeAt(Organization $gym, CarbonImmutable $now): int
    {
        $lastDay = null;

        if (! app(Packages::class)->includes(Feature::Classes)) {
            $lastDay = ClassSchedule::lastDayStillUsed($gym);

            if ($lastDay === null) {
                return 0;
            }
        }

        return (int) ClassSchedule::query()->running($gym->today())->get()
            ->sum(fn (ClassSchedule $schedule): int => $schedule->makeClassesAhead($now, $lastDay));
    }
}
