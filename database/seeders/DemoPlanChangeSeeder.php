<?php

namespace Database\Seeders;

use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Events\PlanChanged;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Changing plans at Demo Gym (ADR 0078): Helen paid for Monthly 12 days ago
 * and changed to 3 Months today, with the rest still to pay. `make demo` runs
 * it last; it adds nothing the second time, and tells nobody.
 */
class DemoPlanChangeSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (Membership::query()->whereNotNull('changed_to_id')->exists()) {
                $this->command?->info('Demo Gym already has a member who changed plans.');

                return false;
            }

            $today = $gym->today();
            $main = Branch::query()->where('name', 'Main Branch')->firstOrFail();
            $desk = Staff::query()->whereRelation('user', 'email', 'frontdesk@demo-gym.test')->firstOrFail();

            $helen = new Member(['full_name' => 'Helen Mulugeta', 'phone' => '0922000010']);
            $helen->homeBranch()->associate($main);
            $helen->save();

            $monthly = Membership::sell($helen, Plan::query()->where('name', 'Monthly')->firstOrFail(), $today->subDays(12), $desk);
            Payment::receive($monthly, $monthly->price, PaymentMethod::Telebirr, 'DEMO78HELEN', $main, $today->subDays(12), $desk);

            $threeMonths = Plan::query()->where('name', '3 Months')->firstOrFail();
            $new = PlanChange::make($monthly, $threeMonths, PriceChoice::full($threeMonths->price), $desk, $today);

            $this->command?->info("Helen Mulugeta changed from Monthly to 3 Months today, and owes {$new->price->subtract(Payment::balanceOf($new)->amountPaid)->format()}.");

            return true;
        }), [PlanChanged::class, PaymentRecorded::class]);
    }
}
