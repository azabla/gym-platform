<?php

namespace App\Console\Commands;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\TrainingSessionSoon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reminds members of their booked training sessions about two hours before
 * (ADR 0052), once each. Runs every quarter of an hour over the gyms that
 * aren't paused.
 */
class RemindTrainingSessions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'training:remind-sessions';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind members of training sessions starting within two hours';

    public function handle(CurrentOrganization $currentOrganization): int
    {
        $now = CarbonImmutable::now();
        $reminded = 0;

        foreach (Organization::query()->active()->get() as $gym) {
            $reminded += $currentOrganization->run($gym, function () use ($now): int {
                $sessions = TrainingSession::remindersDue($now);

                foreach ($sessions as $session) {
                    $session->member()->firstOrFail()->notify(TrainingSessionSoon::for($session));
                    $session->markReminded($now);
                }

                return $sessions->count();
            });
        }

        $this->info("Reminded {$reminded} training sessions.");

        return self::SUCCESS;
    }
}
