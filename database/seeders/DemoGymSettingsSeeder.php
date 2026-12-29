<?php

namespace Database\Seeders;

use App\Domains\Billing\Events\InvoiceRaised;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * A gym with its own numbers that doesn't use everything (ADR 0082): Bole
 * Fitness lets members cancel a class until 6 hours before, reminds them 10
 * and 2 days before a membership ends, and has switched off the shop, and
 * member invoices with one still to be paid. `make demo` runs it after
 * DemoBillingSeeder; it adds nothing the second time, and messages nobody.
 */
class DemoGymSettingsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'bole-fitness')->first();

        if ($gym === null) {
            $this->command?->warn('Bole Fitness is not there. Run DemoBillingSeeder first.');

            return;
        }

        $currentOrganization->run($gym, function () use ($gym): void {
            if (GymRules::query()->exists() || HiddenFeature::query()->exists()) {
                $this->command?->info('Bole Fitness already has its own settings.');

                return;
            }

            Event::fakeFor(fn () => DB::transaction(fn () => $this->settle($gym)), [InvoiceRaised::class]);
            $this->command?->info('Bole Fitness has its own numbers, no shop, and one member invoice to finish.');
        });
    }

    private function settle(Organization $gym): void
    {
        $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
        $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
        $this->receptionist($gym, $main);

        $member = new Member(['full_name' => 'Dawit Alemu', 'phone' => '0911000012']);
        $member->homeBranch()->associate($main);
        $member->save();
        Invoice::raise($owner, $member, $main, [
            ['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300'), 'charge_id' => null],
        ], $gym->today()->addDays(7));

        GymRules::of($gym)->set(['class_cancel_hours' => 6, 'membership_reminder_days' => [10, 2], 'membership_sms_day' => 2, 'inside_minutes' => 120], $owner);
        HiddenFeature::setTo($gym, [Feature::Shop, Feature::Invoices], $owner);
    }

    private function receptionist(Organization $gym, Branch $main): Staff
    {
        $user = User::query()->firstOrCreate(['email' => 'frontdesk@bole-fitness.test'], ['name' => 'Bole Receptionist', 'phone' => '+251911000011', 'password' => 'password']);
        $receptionist = $gym->staff()->create(['user_id' => $user->id, 'role' => StaffRole::Receptionist]);
        $receptionist->assignToBranches($main);

        return $receptionist;
    }
}
