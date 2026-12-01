<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Offer results at Demo Gym (ADR 0064): two members to win back come back
 * with their "Win back" codes, buying Monthly at 25% off; one pays in full,
 * the other half. Run it after DemoOfferSeeder, as `make demo` does; it adds
 * nothing the second time, and tells no member.
 */
class DemoOfferResultsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            $codes = PromoCode::query()->where('offer', DemoOfferSeeder::OFFER)->with('member')->orderBy('id')->get();
            $monthly = Plan::query()->where('name', 'Monthly')->first();

            if ($codes->isEmpty() || $monthly === null) {
                $this->command?->warn('Run DemoOfferSeeder first: Demo Gym has no "Win back" offer.');

                return false;
            }

            if (Membership::query()->whereIn('promo_code_id', $codes->modelKeys())->exists()) {
                $this->command?->info('Members have come back with "Win back" already.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();

            foreach ($codes->take(2)->values() as $index => $code) {
                if ($code->member === null) {
                    continue;
                }

                $membership = Membership::sell($code->member, $monthly, $gym->today(), $owner, promoCode: $code);
                $paid = $index === 0 ? $membership->price : Money::ofMinor(intdiv($membership->price->minor, 2));
                Payment::receive($membership, $paid, PaymentMethod::Cash, null, $main, $gym->today(), $owner);
            }

            $this->command?->info('Two members came back with "Win back".');

            return true;
        }), [PaymentRecorded::class]);
    }
}
