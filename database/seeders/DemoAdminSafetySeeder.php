<?php

namespace Database\Seeders;

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Admin safety and fair pauses (ADR 0048), to look around: a platform admin
 * (Platform Support, 0911000091, "password", who sets up an authenticator
 * app on first sign-in), their support visit to Demo Gym two days ago,
 * Adama Fitness paused for ten days and resumed with its member's
 * membership extended, and Merkato Fitness closed five days ago, whose owner
 * (0911000040) can still download its data. Run it after the base seed, as
 * `make demo` does; it adds nothing the second time.
 */
class DemoAdminSafetySeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        if (Organization::query()->where('slug', 'merkato-fitness')->exists()) {
            $this->command?->info('The demo admin safety data is already there.');

            return;
        }

        $demo = Organization::query()->where('slug', 'demo-gym')->firstOrFail();
        $now = CarbonImmutable::now();
        $admin = User::query()->firstOrCreate(
            ['email' => 'support@platform.test'],
            ['name' => 'Platform Support', 'phone' => '+251911000091', 'password' => 'password'],
        );
        $admin->makePlatformAdmin();

        $this->at($now->subDays(2), function () use ($admin, $demo): void {
            SupportVisit::start($admin, $demo, 'Owner called: the members list shows the wrong branch.')->end();
        });

        // Adama Fitness: a member's month from 20 days ago, then shut for ten days and resumed today.
        $adama = $this->gym($currentOrganization, 'Adama Fitness', 'adama-fitness', '+251911000050');
        $membership = $this->at($now->subDays(20), fn (): Membership => $currentOrganization->run($adama, function () use ($adama): Membership {
            $owner = Staff::query()->where('role', StaffRole::Owner)->firstOrFail();
            $plan = Plan::query()->create(['name' => 'Monthly', 'price' => Money::of('1,500'), 'duration_count' => 1, 'duration_unit' => DurationUnit::Month]);
            $member = new Member;
            $member->fill(['full_name' => 'Kidist Alemayehu', 'phone' => PhoneNumber::of('0944 55 00 01')->e164]);
            $member->organization()->associate($adama);
            $member->homeBranch()->associate($adama->branches()->firstOrFail());
            $member->save();

            return Membership::sell($member, $plan, $adama->today(), $owner);
        }));
        $this->at($now->subDays(10), fn () => $adama->suspend($admin, 'Owner asked to shut for renovation.'));
        $adama->refresh()->resume($admin, 'Renovation done.');

        // Merkato Fitness: closed five days ago; its owner downloads its data until the erase date.
        $merkato = $this->gym($currentOrganization, 'Merkato Fitness', 'merkato-fitness', '+251911000040');
        $this->at($now->subDays(5), fn () => $merkato->close($admin, 'Owner sold the gym.'));

        $endsOn = (string) Membership::query()->acrossOrganizations()->whereKey($membership->getKey())->value('ends_on');
        $this->command?->info("Platform Support (0911000091) visited Demo Gym; Adama Fitness was paused and resumed, its membership now ending on {$endsOn}; Merkato Fitness is closed.");
    }

    /**
     * A small gym with one branch and an owner, who signs in with "password".
     */
    private function gym(CurrentOrganization $currentOrganization, string $name, string $slug, string $ownerPhone): Organization
    {
        $gym = Organization::query()->firstOrCreate(['slug' => $slug], ['name' => $name]);

        $currentOrganization->run($gym, function () use ($gym, $name, $slug, $ownerPhone): void {
            $gym->branches()->firstOrCreate(['code' => 'MAIN'], ['name' => 'Main Branch']);
            $owner = User::query()->firstOrCreate(
                ['email' => "owner@{$slug}.test"],
                ['name' => "{$name} Owner", 'phone' => $ownerPhone, 'password' => 'password'],
            );
            $gym->staff()->firstOrCreate(['user_id' => $owner->id], ['role' => StaffRole::Owner]);
        });

        return $gym;
    }

    /**
     * Do something as if it were then.
     *
     * @template T
     *
     * @param  callable(): T  $what
     * @return T
     */
    private function at(CarbonImmutable $moment, callable $what): mixed
    {
        CarbonImmutable::setTestNow($moment);

        try {
            return $what();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
