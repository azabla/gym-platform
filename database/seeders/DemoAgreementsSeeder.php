<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PartsAgreed;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Paying in parts at Demo Gym (ADR 0077): Tigist pays what they still owe in
 * two parts, the first 3 days late, and Meron pays for Monthly in three, the
 * first paid today. `make demo` runs it last; it adds nothing the second
 * time, and tells nobody.
 */
class DemoAgreementsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (PaymentAgreement::query()->exists()) {
                $this->command?->info('Demo Gym already has members paying in parts.');

                return false;
            }

            $today = $gym->today();
            $main = Branch::query()->where('name', 'Main Branch')->firstOrFail();
            $desk = Staff::query()->whereRelation('user', 'email', 'frontdesk@demo-gym.test')->firstOrFail();
            $tigist = Member::query()->where('phone', PhoneNumber::of('0922 34 56 78')->e164)->firstOrFail();

            $owing = Membership::query()->whereBelongsTo($tigist)->notCancelled()->orderBy('id')->get()
                ->first(fn (Membership $membership): bool => Payment::balanceOf($membership)->balanceDue->isPositive());

            if ($owing !== null) {
                $late = PaymentAgreement::agree($owing, PaymentAgreement::suggest($owing, 2), $desk, 'Pays after payday');
                // Agreed 10 days ago, so its first part is 3 days late, when the late reminder goes out.
                $late->forceFill(['agreed_on' => $today->subDays(10)->toDateString()])->save();
                $late->parts()->where('number', 1)->update(['due_on' => $today->subDays(3)->toDateString()]);
            }

            $meron = new Member(['full_name' => 'Meron Assefa', 'phone' => '0922000009']);
            $meron->homeBranch()->associate($main);
            $meron->save();

            $monthly = Plan::query()->where('name', 'Monthly')->firstOrFail();
            $membership = Membership::sell($meron, $monthly, $today, $desk);
            $parts = PaymentAgreement::suggest($membership, 3);
            PaymentAgreement::agree($membership, $parts, $desk);
            Payment::receive($membership, $parts[0]['amount'], PaymentMethod::Cash, null, $main, $today, $desk);

            $this->command?->info('Demo Gym has two members paying in parts: Tigist Haile, 3 days late with the first, and Meron Assefa, who paid the first of three today.');

            return true;
        }), [PartsAgreed::class, PaymentRecorded::class]);
    }
}
