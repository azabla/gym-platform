<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->water = Product::factory()->for($this->gym)->create(['name' => 'Water 500 ml', 'price' => Money::of('25'), 'cost_minor' => 1500, 'low_stock_at' => 5]);
    $this->bar = Product::factory()->for($this->gym)->create(['name' => 'Protein bar', 'price' => Money::of('120'), 'cost_minor' => null, 'low_stock_at' => 2]);
    $this->route = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('lists products, receives a delivery, shows the stock and counts it', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson(($this->route)('products.index'))
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Protein bar')
        ->assertJsonPath('data.1.cost.amount_minor', 1500);

    $this->postJson(($this->route)('stock.deliveries.store'), ['branch_id' => $this->main->id, 'lines' => [['product_id' => $this->water->id, 'quantity' => 24]], 'note' => 'From Moha'])
        ->assertCreated()
        ->assertJsonPath('data.0.in_stock', 24);

    $this->getJson(($this->route)('stock.index'))
        ->assertOk()
        ->assertJsonPath('data.1.product.name', 'Water 500 ml')
        ->assertJsonPath('data.1.branches.0.in_stock', 24)
        ->assertJsonPath('data.1.running_low', false)
        ->assertJsonPath('data.0.running_low', true);

    $this->postJson(($this->route)('stock.counts.store'), ['branch_id' => $this->main->id, 'product_id' => $this->water->id, 'counted' => 22])
        ->assertCreated()
        ->assertJsonPath('data.difference', -2);

    $this->postJson(($this->route)('stock.deliveries.store'), ['branch_id' => $this->bole->id, 'lines' => [['product_id' => $this->water->id, 'quantity' => 1]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch_id');
});

it('lets receptionists receive but not count, and hides the cost from them', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->getJson(($this->route)('products.index'))->assertOk()->assertJsonMissingPath('data.1.cost');
    $this->postJson(($this->route)('stock.counts.store'), ['branch_id' => $this->main->id, 'product_id' => $this->water->id, 'counted' => 1])->assertForbidden();
});

it('sells to a walk-in and to a member on an invoice, lists, shows and voids the sales', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    StockMovement::receive($owner, $this->main, [['product' => $this->water, 'quantity' => 24], ['product' => $this->bar, 'quantity' => 3]]);
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $walkIn = $this->postJson(($this->route)('shop-sales.store'), [
        'branch_id' => $this->main->id,
        'lines' => [['product_id' => $this->water->id, 'quantity' => 2]],
        'how' => 'telebirr',
        'reference' => 'tb 123 45',
    ])
        ->assertCreated()
        ->assertJsonPath('data.number', 'SALE-1')
        ->assertJsonPath('data.member', null)
        ->assertJsonPath('data.total.amount_minor', 5000)
        ->assertJsonPath('data.payments.0.method', 'telebirr')
        ->json('data.id');

    expect(Payment::query()->sole()->reference)->toBe('TB12345');

    $onInvoice = $this->postJson(($this->route)('shop-sales.store'), [
        'branch_id' => $this->main->id,
        'member_id' => $this->member->id,
        'lines' => [['product_id' => $this->bar->id, 'quantity' => 1]],
        'how' => 'invoice',
        'due_on' => '2026-12-31',
    ])
        ->assertCreated()
        ->assertJsonPath('data.invoice.number', 'INV-1')
        ->assertJsonPath('data.payments', [])
        ->json('data.id');

    $this->getJson(($this->route)('shop-sales.index', ['walk_in' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $walkIn);

    $this->getJson(($this->route)('shop-sales.show', ['shop_sale' => $onInvoice]))->assertOk()->assertJsonPath('data.lines.0.description', 'Protein bar');

    $this->postJson(($this->route)('shop-sales.void', ['shop_sale' => $walkIn]), ['reason' => 'Brought back'])
        ->assertOk()
        ->assertJsonPath('data.voided.reason', 'Brought back')
        ->assertJsonPath('data.payments.0.voided', true);

    expect(StockMovement::levelOf($this->water, $this->main))->toBe(24);
});

it('refuses a sale the rules refuse, as a 422', function (array $sale, string $field) {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    StockMovement::receive($owner, $this->main, [['product' => $this->bar, 'quantity' => 3]]);
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson(($this->route)('shop-sales.store'), [
        'branch_id' => $this->main->id,
        'lines' => [['product_id' => $this->bar->id, 'quantity' => 1]],
        'how' => 'cash',
        ...$sale,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(ShopSale::query()->count())->toBe(0);
})->with([
    'an unknown product' => [['lines' => [['product_id' => 0, 'quantity' => 1]]], 'lines.0.product_id'],
    'online' => [['how' => 'chapa'], 'how'],
    'a transaction number for cash' => [['reference' => 'ABC'], 'reference'],
    'no transaction number for Telebirr' => [['how' => 'telebirr'], 'reference'],
    'an invoice for a walk-in' => [['how' => 'invoice'], 'member_id'],
    'a branch they don\'t work at' => [['branch_id' => 0], 'branch_id'],
]);

it('refuses more than the branch has, in the stock rules\' words', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    StockMovement::receive($owner, $this->main, [['product' => $this->bar, 'quantity' => 3]]);
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson(($this->route)('shop-sales.store'), ['branch_id' => $this->main->id, 'lines' => [['product_id' => $this->bar->id, 'quantity' => 4]], 'how' => PaymentMethod::Cash->value])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Only 3 Protein bar left at Main.');
});

it('downloads the shop sales with cost and margin, and the stock over the period', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));
    StockMovement::receive($owner, $this->main, [['product' => $this->water, 'quantity' => 20]]);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    StockMovement::receive($owner, $this->main, [['product' => $this->water, 'quantity' => 4], ['product' => $this->bar, 'quantity' => 3]]);
    ShopSale::sell($owner, $this->main, null, [['product' => $this->water, 'quantity' => 2], ['product' => $this->bar, 'quantity' => 1]], PaymentMethod::Cash);
    ShopSale::sellOnInvoice($owner, $this->main, $this->member, [['product' => $this->water, 'quantity' => 1]])->void($owner, 'Mistake');
    actingAsStaff($this->gym, StaffRole::Accountant, $this->main);

    $sales = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/shop-sales?from=2026-12-16&to=2026-12-16')->assertOk());
    expect($sales[0])->toContain('Cost', 'Margin')
        ->and(array_slice($sales[1], 0, 13))->toBe(['SALE-1', '2026-12-16', 'Main', 'Walk-in', 'Water 500 ml', '2', '25.00', '50.00', '15.00', '30.00', '20.00', 'ETB', 'Cash'])
        ->and(array_slice($sales[2], 4, 7))->toBe(['Protein bar', '1', '120.00', '120.00', '', '', ''])
        ->and($sales[3][12])->toBe('Invoice INV-1')
        ->and($sales[3][15])->toBe('Mistake');

    $stock = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/stock?from=2026-12-16&to=2026-12-16')->assertOk());
    expect($stock[0])->toBe(['Product', 'Branch', 'At the start', 'Received', 'Sold', 'Back from voided sales', 'Counted difference', 'At the end', 'Low at', 'Running low', 'Cost each', 'Worth at cost', 'Currency', 'Archived'])
        ->and(array_slice($stock[1], 0, 12))->toBe(['Water 500 ml', 'Main', '20', '4', '3', '1', '0', '22', '5', 'No', '15.00', '330.00'])
        ->and(array_slice($stock[2], 0, 10))->toBe(['Protein bar', 'Main', '0', '3', '1', '0', '0', '2', '2', 'Yes']);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->get('/api/v1/organizations/demo-gym/reports/stock')->assertForbidden();
});
