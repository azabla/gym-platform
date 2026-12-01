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
 * demo member, is sold a Yoga drop-in, so she has one class left; the demo's
 * training already has a pack with one session left to book. Then
 * `php artisan notifications:send-pack-reminders` tells them. Run it after
 * DemoClassPassesSeeder, as `make demo` does; it adds nothing the second time.
 */
class DemoPackRemindersSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            $dropIn = ClassPassType::query()->where('name', 'Yoga drop-in')->first();
            $tigist = Member::query()->where('phone', PhoneNumber::of('0922 34 56 78')->e164)->first();

            if ($dropIn === null || $tigist === null) {
                $this->command?->warn('Run DemoClassPassesSeeder first: Demo Gym sells no Yoga drop-in.');

                return false;
            }

            if (ClassPass::query()->where('member_id', $tigist->id)->where('class_pass_type_id', $dropIn->id)->exists()) {
                $this->command?->info('Tigist already has a Yoga drop-in.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
            ClassPass::sell($tigist, $dropIn, $main, $owner);

            $this->command?->info('Tigist has a Yoga drop-in with one class left.');

            return true;
        });
    }
}
