<?php

namespace App\Console\Commands;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Jobs\GiveScheduledOffer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class GiveDueOffers extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'offers:give-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Give the offers scheduled for later whose time has come';

    /**
     * Execute the console command. It runs every minute and queues a job for
     * each due offer of every gym; the job gives each one once, however
     * often it is queued. See ADR 0064.
     */
    public function handle(): int
    {
        $due = 0;

        ScheduledOffer::query()
            ->acrossOrganizations()
            ->due()
            // A paused gym's offers wait, and go out once it is resumed (ADR 0043).
            ->whereHas('organization', fn (Builder $gym): Builder => $gym->whereNull('suspended_at'))
            ->orderBy('send_at')
            ->each(function (ScheduledOffer $offer) use (&$due): void {
                GiveScheduledOffer::dispatch($offer);
                $due++;
            });

        $this->info("Queued {$due} due ".Str::plural('offer', $due).'.');

        return self::SUCCESS;
    }
}
