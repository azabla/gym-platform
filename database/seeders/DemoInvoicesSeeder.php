<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\InvoiceRaised;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Invoices at Demo Gym (ADR 0071): a price list of charges (Locker for a
 * month, Towel, Lost key), an invoice for a locker and a towel the receptionist
 * raised and took part of in cash, and one for a lost key left open, due in a
 * week, for the member to pay in the app. Run it after `make fresh`, as
 * `make demo` does; it adds nothing the second time, and tells no member.
 */
class DemoInvoicesSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (Charge::query()->withTrashed()->exists()) {
                $this->command?->info('Demo Gym already keeps a price list of charges.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $receptionist = $gym->staff()->where('role', StaffRole::Receptionist)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();

            $locker = new Charge(['name' => 'Locker for a month', 'price' => Money::of('300')]);
            $locker->save();
            $towel = new Charge(['name' => 'Towel', 'price' => Money::of('50')]);
            $towel->save();
            $lostKey = new Charge(['name' => 'Lost key', 'price' => Money::of('150')]);
            $lostKey->save();

            $members = Member::query()->where('home_branch_id', $main->id)->whereNull('erased_at')->orderBy('id')->limit(2)->get();

            if ($members->count() < 2) {
                $this->command?->warn('Demo Gym has too few members at Main for the demo invoices.');

                return true;
            }

            $partPaid = Invoice::raise($receptionist, $members[0], $main, [
                ['description' => $locker->name, 'quantity' => 1, 'unit_price' => $locker->price, 'charge_id' => $locker->id],
                ['description' => $towel->name, 'quantity' => 1, 'unit_price' => $towel->price, 'charge_id' => $towel->id],
            ], $gym->today()->addDays(14));
            Payment::receive($partPaid, Money::of('200'), PaymentMethod::Cash, null, $main, $gym->today(), $receptionist);

            Invoice::raise($owner, $members[1], $main, [
                ['description' => $lostKey->name, 'quantity' => 1, 'unit_price' => $lostKey->price, 'charge_id' => $lostKey->id],
            ], $gym->today()->addDays(7), 'The locker key from 12 December.');

            $this->command?->info("Demo Gym keeps a price list; {$members[0]->full_name} owes 150 ETB on {$partPaid->label()}, and {$members[1]->full_name} has a lost key to pay in the app.");

            return true;
        }), [InvoiceRaised::class, PaymentRecorded::class]);
    }
}
