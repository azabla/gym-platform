<?php

namespace App\Console\Commands;

use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class EraseStaleLeads extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leads:erase-stale';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Erase leads that never joined, 12 months after anything last happened to them';

    /**
     * Runs daily over every gym, paused ones too, as keeping someone's
     * details doesn't wait for the gym (ADR 0075): a lead that never joined,
     * with nothing logged or changed for 12 months, goes with its history.
     * Joined leads stay with their member and go when the member is erased.
     */
    public function handle(): int
    {
        $erased = Lead::query()->acrossOrganizations()
            ->where('status', '<>', LeadStatus::Joined->value)
            ->where('last_activity_at', '<', CarbonImmutable::now()->subMonths(Lead::KEPT_MONTHS))
            ->delete();

        $this->info("Erased {$erased} ".Str::plural('lead', (int) $erased).'.');

        return self::SUCCESS;
    }
}
