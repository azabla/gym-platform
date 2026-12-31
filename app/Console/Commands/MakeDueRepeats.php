<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class MakeDueRepeats extends Command
{
    use RunsForEachGym;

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
    public function handle(): int
    {
        $made = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), fn (Organization $gym): int => RepeatingOffer::makeDue($gym) + RepeatingAnnouncement::makeDue($gym));

        $this->info("Made {$made} ".Str::plural('run', $made).'.');

        return $this->outcome();
    }
}
