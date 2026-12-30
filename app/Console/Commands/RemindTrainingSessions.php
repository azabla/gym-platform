<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\TrainingSessionSoon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reminds members of their booked training sessions at the hours before
 * the gym chose (ADR 0052, 0082), once each. Runs every quarter of an hour over the gyms that
 * aren't paused.
 */
class RemindTrainingSessions extends Command
{
    use RunsForEachGym;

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
    protected $description = 'Remind members of training sessions starting soon';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $reminded = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), function (Organization $gym) use ($now): int {
            $sessions = TrainingSession::remindersDue($gym, $now);

            foreach ($sessions as $session) {
                $session->member()->firstOrFail()->notify(TrainingSessionSoon::for($session));
                $session->markReminded($now);
            }

            return $sessions->count();
        });

        $this->info("Reminded {$reminded} training sessions.");

        return $this->outcome();
    }
}
