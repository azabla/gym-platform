<?php

namespace Database\Seeders;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Events\ProgressGoalReached;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Domains\Training\Models\TrainingPack;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Member progress at Demo Gym (ADR 0074): Abebe's first trainee measured
 * weekly since their training started, with a weight goal still open and a
 * waist goal already reached, and one weigh-in the member recorded in the
 * app. Run it after DemoTrainingSeeder, as `make demo` does; it adds
 * nothing the second time, and tells no member.
 */
class DemoProgressSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (Measurement::query()->exists()) {
                $this->command?->info('Demo Gym already follows members\' progress.');

                return false;
            }

            $pack = TrainingPack::query()
                ->whereRelation('trainer.user', 'email', 'trainer1@demo-gym.test')
                ->whereNull('cancelled_at')
                ->with(['member', 'trainer'])
                ->orderBy('id')
                ->first();

            if ($pack === null || $pack->member === null || $pack->trainer === null) {
                $this->command?->warn('Run DemoTrainingSeeder first: progress is followed by a trainer.');

                return false;
            }

            [$member, $abebe, $today] = [$pack->member, $pack->trainer, $gym->today()];
            $startedOn = $pack->starts_on;

            Measurement::record($member, $startedOn, ['weight' => 84.0, 'height' => 175, 'body_fat' => 24.5, 'waist' => 94.0, 'resting_heart_rate' => 72], $abebe, 'First assessment');
            ProgressGoal::set($member, Measure::Weight, 78, $today->addMonths(3), $abebe);
            ProgressGoal::set($member, Measure::Waist, 92, null, $abebe);

            foreach ([[7, 83.2, 93.1], [14, 82.6, 92.4], [21, 81.9, 91.8]] as [$days, $weight, $waist]) {
                if ($startedOn->addDays($days)->lessThanOrEqualTo($today)) {
                    Measurement::record($member, $startedOn->addDays($days), ['weight' => $weight, 'waist' => $waist], $abebe);
                }
            }

            Measurement::record($member, $today->subDays(2), ['weight' => 81.5], null, 'Home scale');

            $this->command?->info("{$member->full_name}'s progress with Abebe: weekly measurements, a weight goal open and a waist goal reached.");

            return true;
        }), [ProgressGoalReached::class]);
    }
}
