<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ChargeNoShows extends Command
{
    use RunsForEachGym;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fees:charge-no-shows';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Charge members marked a no-show an hour ago the fee for not coming';

    /**
     * Execute the console command. It runs every quarter of an hour over the
     * gyms that aren't paused, charging each no-show once (ADR 0087).
     */
    public function handle(): int
    {
        $failed = 0;

        $charged = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), function (Organization $gym) use (&$failed): int {
            $done = MissedFees::chargeNoShows($gym, CarbonImmutable::now());
            $failed += $done['failed'];

            return $done['charged'];
        });

        $this->info("Charged {$charged} ".Str::plural('no-show', $charged).'.');

        if ($failed > 0) {
            $this->error("{$failed} could not be charged.");

            return self::FAILURE;
        }

        return $this->outcome();
    }
}
