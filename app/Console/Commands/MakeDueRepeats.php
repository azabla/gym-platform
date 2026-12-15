<?php

namespace App\Console\Commands;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class MakeDueRepeats extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'repeats:make-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Make the runs of repeating offers and announcements due within a day';

    /**
     * Execute the console command. It runs every 15 minutes over the gyms
     * that aren't paused, making each run a day ahead, once (ADR 0066).
     */
    public function handle(CurrentOrganization $currentOrganization): int
    {
        $made = 0;

        Organization::query()->active()->orderBy('id')->each(function (Organization $gym) use ($currentOrganization, &$made): void {
            $made += $currentOrganization->run($gym, fn (): int => RepeatingOffer::makeDue($gym) + RepeatingAnnouncement::makeDue($gym));
        });

        $this->info("Made {$made} ".Str::plural('run', $made).'.');

        return self::SUCCESS;
    }
}
