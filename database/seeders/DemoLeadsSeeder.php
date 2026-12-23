<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Events\LeadSignedUp;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Leads at Demo Gym (ADR 0075): a plan for free trials, and a lead at each
 * stage: signed up online and to call today, called and to follow up
 * tomorrow, on trial, joined, and lost. `make demo` runs it last; it adds
 * nothing the second time, and tells nobody.
 */
class DemoLeadsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (Lead::query()->exists()) {
                $this->command?->info('Demo Gym already has leads.');

                return false;
            }

            $main = Branch::query()->where('name', 'Main Branch')->firstOrFail();
            $desk = Staff::query()->whereRelation('user', 'email', 'frontdesk@demo-gym.test')->firstOrFail();
            $monthly = Plan::query()->where('name', 'Monthly')->firstOrFail();
            $today = $gym->today();

            $trialDay = Plan::query()->firstOrCreate(['name' => 'Trial day'], [
                'description' => 'One free day, for someone thinking of joining.',
                'price' => Money::zero(),
                'duration_count' => 1,
                'duration_unit' => DurationUnit::Day,
                'for_trials' => true,
            ]);

            Lead::add('Selamawit Girma', PhoneNumber::of('0922000001'), LeadSource::OnlineForm, $main, null, interest: 'Group classes in the evening');

            Lead::add('Yared Mekonnen', PhoneNumber::of('0922000002'), LeadSource::PhoneCall, $main, $desk, interest: 'A monthly plan, mornings', assignedTo: $desk)
                ->logNote(LeadNoteKind::Call, 'Asked about prices; will decide with his brother.', $desk, $today->addDay());

            Lead::add('Meron Assefa', PhoneNumber::of('0922000003'), LeadSource::Referral, $main, $desk, interest: 'Heard of us from a friend who trains here')
                ->startTrial($desk, $main, $trialDay);

            $joined = Lead::add('Bereket Hailu', PhoneNumber::of('0922000004'), LeadSource::SocialMedia, $main, $desk);
            $membership = Membership::sell($joined->register($desk, $main), $monthly, $today, $desk);
            Payment::receive($membership, $membership->price, PaymentMethod::Cash, null, $main, $today, $desk);

            Lead::add('Kaleb Worku', PhoneNumber::of('0922000005'), LeadSource::Desk, $main, $desk)
                ->lose('Too far from home', $desk);

            $this->command?->info('Demo Gym has five leads: one from the sign-up page to call today, one to call tomorrow, one on trial, one joined and one lost.');

            return true;
        }), [LeadSignedUp::class, PaymentRecorded::class]);
    }
}
