<?php

namespace Database\Seeders;

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Database\Seeder;

/**
 * The desk and the door at Demo Gym (ADR 0050): the Day Pass is sold to
 * walk-ins, two visitors walked in today at Main, and a member whose
 * membership expired was turned away twice, so the door screen, the
 * daily closing and the reports have something to show. Run it after
 * DemoActivitySeeder, as `make demo` does; it adds nothing the second time.
 */
class DemoDeskSeeder extends Seeder
{
    /** [name, phone] of today's walk-ins. */
    private const WALK_INS = [['Mekdes Haile', '0955 00 00 01'], ['Robel Getachew', '0955 00 00 02']];

    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            $dayPass = Plan::query()->where('name', 'Day Pass')->first();

            if ($dayPass === null || $dayPass->sold_to_walk_ins) {
                $this->command?->info('The demo desk is already there, or there is no Day Pass.');

                return false;
            }

            $dayPass->update(['sold_to_walk_ins' => true]);
            $desk = $gym->staff()->where('role', StaffRole::Receptionist)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
            $today = $gym->today();

            foreach (self::WALK_INS as [$name, $phone]) {
                $visitor = new Member;
                $visitor->fill(['full_name' => $name, 'phone' => PhoneNumber::of($phone)->e164]);
                $visitor->organization()->associate($gym);
                $visitor->homeBranch()->associate($main);
                $visitor->save();

                $membership = Membership::sellAt(Pricing::bestFor($visitor, $dayPass, $today, null), $visitor, $dayPass, $today, $desk);
                Payment::receive($membership, $membership->price, PaymentMethod::Cash, null, $main, $today, $desk);
                CheckIn::atDesk($visitor, $main, $desk);
            }

            $expired = Member::query()->where('full_name', 'Lidya Negash')->first();

            if ($expired !== null) {
                CheckIn::atDesk($expired, $main, $desk);
                CheckIn::atDesk($expired, $main, $desk);
            }

            $this->command?->info('The Day Pass is sold to walk-ins; two visitors walked in at Main, and Lidya Negash was turned away twice.');

            return true;
        });
    }
}
