<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Events\LeadSignedUp;
use App\Domains\Memberships\Events\PromoCodeGivenToMember;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Refer a friend at Demo Gym (ADR 0076): 300 ETB for the member and 10% for
 * the friend, and three friends Tigist sent: one who signed up with her
 * link, one registered with a welcome code, and one who joined and earned
 * her a code. `make demo` runs it last; it adds nothing the second time,
 * and tells nobody.
 */
class DemoReferralsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (ReferralTerms::query()->exists()) {
                $this->command?->info('Demo Gym already has refer a friend.');

                return false;
            }

            $main = Branch::query()->where('name', 'Main Branch')->firstOrFail();
            $desk = Staff::query()->whereRelation('user', 'email', 'frontdesk@demo-gym.test')->firstOrFail();
            $monthly = Plan::query()->where('name', 'Monthly')->firstOrFail();
            $tigist = Member::query()->where('phone', PhoneNumber::of('0922 34 56 78')->e164)->firstOrFail();

            ReferralTerms::of($gym)->set(reward: '300', welcome: '10%');

            Lead::add('Rahel Tadesse', PhoneNumber::of('0922000006'), LeadSource::OnlineForm, $main, null, interest: 'Mornings, with my friend', referredBy: $tigist);

            Lead::add('Liya Bekele', PhoneNumber::of('0922000007'), LeadSource::Referral, $main, $desk, referredBy: $tigist)->register($desk, $main);

            $joined = Lead::add('Nahom Desta', PhoneNumber::of('0922000008'), LeadSource::Referral, $main, $desk, referredBy: $tigist);
            $membership = Membership::sell($joined->register($desk, $main), $monthly, $gym->today(), $desk);
            Payment::receive($membership, $membership->price, PaymentMethod::Cash, null, $main, $gym->today(), $desk);
            $reward = Referrals::reward($membership);

            $this->command?->info("Demo Gym gives 300 ETB for bringing a friend and 10% to the friend. Tigist (code {$tigist->referral_code}) sent three, and earned {$reward?->code}.");

            return true;
        }), [LeadSignedUp::class, PaymentRecorded::class, PromoCodeGivenToMember::class]);
    }
}
