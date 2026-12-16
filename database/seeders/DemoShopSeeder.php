<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\InvoiceRaised;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * The desk shop at Demo Gym (ADR 0073): four products with cost prices, a
 * delivery at Main (a towel left, so it is running low), two waters sold to
 * a walk-in for cash, a protein bar a member took to pay later on an
 * invoice, and the owner's count of the water one short, flagged in the
 * money log. Run it after `make fresh`, as `make demo` does; it adds
 * nothing the second time, and tells no member.
 */
class DemoShopSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (Product::query()->withTrashed()->exists()) {
                $this->command?->info('Demo Gym already sells at the desk shop.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $receptionist = $gym->staff()->where('role', StaffRole::Receptionist)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();

            $products = [];

            foreach ([
                ['Water 500 ml', '25', 1500, 5, 24],
                ['Protein bar', '120', 8000, 3, 10],
                ['Sports drink', '60', 4000, 6, 12],
                ['Gym towel', '350', 22000, 2, 1],
            ] as [$name, $price, $costMinor, $lowAt, $received]) {
                $product = new Product(['name' => $name, 'price' => Money::of($price), 'low_stock_at' => $lowAt]);
                $product->cost_minor = $costMinor;
                $product->save();
                $products[$name] = ['product' => $product, 'quantity' => $received];
            }

            StockMovement::receive($receptionist, $main, array_values($products), 'From the supplier, delivery note 4512');

            ShopSale::sell($receptionist, $main, null, [['product' => $products['Water 500 ml']['product'], 'quantity' => 2]], PaymentMethod::Cash);

            $member = Member::query()->where('home_branch_id', $main->id)->whereNull('erased_at')->orderBy('id')->first();
            $onInvoice = $member === null ? null : ShopSale::sellOnInvoice($receptionist, $main, $member, [['product' => $products['Protein bar']['product'], 'quantity' => 1]], $gym->today()->addDays(7));

            StockMovement::count($owner, $main, $products['Water 500 ml']['product'], 21, 'One bottle missing from the fridge');

            $this->command?->info('Demo Gym sells four products at Main; a walk-in bought two waters'
                .($onInvoice === null ? '' : ", {$member?->full_name} took a protein bar on {$onInvoice->invoice?->label()}")
                .', and the owner counted one water short.');

            return true;
        }), [InvoiceRaised::class, PaymentRecorded::class]);
    }
}
