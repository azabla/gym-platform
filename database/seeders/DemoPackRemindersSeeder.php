<?php

namespace Database\Seeders;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Database\Seeder;

/**
 * Running-low reminders at Demo Gym (ADR 0059): Tigist, the members app's
 * demo member, has "10 classes" bought 8 weeks ago and ending in 3 days with
 * every class left; her training (DemoTrainingSeeder) already has one session
 * left to book. Then `php artisan notifications:send-pack-reminders` tells
 * her of both. Run it after DemoClassPassesSeeder, as `make demo` does; it
 * adds nothing the second time.
 */
class DemoPackRemindersSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            $tenClasses = ClassPassType::query()->where('name', '10 classes')->first();
            $tigist = Member::query()->where('phone', PhoneNumber::of('0922 34 56 78')->e164)->first();

            if ($tenClasses === null || $tigist === null) {
                $this->command?->warn('Run DemoClassPassesSeeder first: Demo Gym sells no "10 classes".');

                return false;
            }

            if (ClassPass::query()->where('member_id', $tigist->id)->where('class_pass_type_id', $tenClasses->id)->exists()) {
                $this->command?->info('Tigist already has 10 classes.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
            $today = $gym->today();
            $pass = ClassPass::sell($tigist, $tenClasses, $main, $owner);
            $pass->forceFill(['starts_on' => $today->subDays(56), 'ends_on' => $today->addDays(3)])->save();

            $this->command?->info('Tigist has 10 classes ending in 3 days.');

            return true;
        });
    }
}
