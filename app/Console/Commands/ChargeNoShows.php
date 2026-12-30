<?php

namespace App\Console\Commands;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ChargeNoShows extends Command
{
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
    public function handle(CurrentOrganization $currentOrganization): int
    {
        $charged = 0;
        $failed = 0;

        Organization::query()->active()->orderBy('id')->each(function (Organization $gym) use ($currentOrganization, &$charged, &$failed): void {
            $done = $currentOrganization->run($gym, fn (): array => MissedFees::chargeNoShows($gym, CarbonImmutable::now()));
            $charged += $done['charged'];
            $failed += $done['failed'];
        });

        $this->info("Charged {$charged} ".Str::plural('no-show', $charged).'.');

        if ($failed > 0) {
            $this->error("{$failed} could not be charged.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
