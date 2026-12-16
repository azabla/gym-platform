<?php

declare(strict_types=1);

use App\Dashboards\StaffDashboard;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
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
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\Payments\Pages\ViewPayment;
use App\Filament\Staff\Resources\ShopSales\Pages\ListShopSales;
use App\Filament\Staff\Resources\ShopSales\Pages\ViewShopSale;
use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use App\Filament\Staff\Widgets\MoneyOverview;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->water = Product::factory()->for($this->gym)->create(['name' => 'Water 500 ml', 'price' => Money::of('25'), 'low_stock_at' => 5]);
    $this->bar = Product::factory()->for($this->gym)->create(['name' => 'Protein bar', 'price' => Money::of('120'), 'low_stock_at' => 2]);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    StockMovement::receive($owner, $this->main, [['product' => $this->water, 'quantity' => 24], ['product' => $this->bar, 'quantity' => 3]]);
});

it('sells to a walk-in from the Shop sales list, paid at once, and shows the sale', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ListShopSales::class)
        ->callAction('sellProducts', [
            'branch_id' => $this->main->id,
            'lines' => [['product_id' => $this->water->id, 'quantity' => 2], ['product_id' => $this->bar->id, 'quantity' => 1]],
            'how' => PaymentMethod::Cash->value,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Sale SALE-1 of '.Money::of('170')->format().' recorded.');
    $undoRepeaterFake();

    $sale = ShopSale::query()->sole();
    expect($sale->member_id)->toBeNull()
        ->and(StockMovement::levelOf($this->water, $this->main))->toBe(22)
        ->and(Payment::query()->sole()->shop_sale_id)->toBe($sale->id);

    Livewire::test(ListShopSales::class)
        ->assertCanSeeTableRecords([$sale])
        ->assertSee(['SALE-1', 'Walk-in', 'Cash'])
        ->filterTable('walk_in', true)
        ->assertCanSeeTableRecords([$sale]);

    Livewire::test(ViewShopSale::class, ['record' => $sale->id])
        ->assertSee(['Water 500 ml', 'Protein bar', 'Walk-in'])
        ->assertActionHidden('void');

    Livewire::test(ViewPayment::class, ['record' => Payment::query()->sole()->id])
        ->assertSee('Sale SALE-1');
});

it('sells to a member on an invoice from the member\'s page, and the manager voids it', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ViewMember::class, ['record' => $this->member->id])
        ->callAction('sellProducts', [
            'branch_id' => $this->main->id,
            'lines' => [['product_id' => $this->bar->id, 'quantity' => 1]],
            'how' => 'invoice',
            'due_on' => '2026-12-31',
        ])
        ->assertHasNoActionErrors();
    $undoRepeaterFake();

    $sale = ShopSale::query()->sole();
    expect($sale->member_id)->toBe($this->member->id)
        ->and($sale->invoice_id)->toBe(Invoice::query()->sole()->id)
        ->and(Payment::query()->count())->toBe(0);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ViewShopSale::class, ['record' => $sale->id])
        ->assertSee(['On invoice INV-1', 'Hana Girma'])
        ->callAction('void', ['reason' => 'Changed their mind'])
        ->assertHasNoActionErrors();

    expect($sale->refresh()->voided_at)->not->toBeNull()
        ->and(Invoice::query()->sole()->cancelled_at)->not->toBeNull()
        ->and(StockMovement::levelOf($this->bar, $this->main))->toBe(3);
});

it('refuses more than the branch has and an invoice for a walk-in, selling nothing', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ListShopSales::class)
        ->callAction('sellProducts', [
            'branch_id' => $this->main->id,
            'lines' => [['product_id' => $this->bar->id, 'quantity' => 4]],
            'how' => PaymentMethod::Cash->value,
        ])
        ->assertNotified('Only 3 Protein bar left at Main.');

    Livewire::test(ListShopSales::class)
        ->callAction('sellProducts', [
            'branch_id' => $this->main->id,
            'lines' => [['product_id' => $this->bar->id, 'quantity' => 1]],
            'how' => 'invoice',
        ])
        ->assertHasActionErrors(['how']);
    $undoRepeaterFake();

    expect(ShopSale::query()->count())->toBe(0);
});

it('shows only the sales at the staff member\'s branches, and trainers none', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    StockMovement::receive($owner, $this->bole, [['product' => $this->water, 'quantity' => 5]]);
    $atMain = ShopSale::sell($owner, $this->main, null, [['product' => $this->water, 'quantity' => 1]], PaymentMethod::Cash);
    $atBole = ShopSale::sell($owner, $this->bole, null, [['product' => $this->water, 'quantity' => 1]], PaymentMethod::Cash);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);
    Livewire::test(ListShopSales::class)
        ->assertCanSeeTableRecords([$atBole])
        ->assertCanNotSeeTableRecords([$atMain]);

    actingAsStaffInPanel($this->gym, StaffRole::Trainer, $this->main);
    $this->get(ShopSaleResource::getUrl('index'))->assertForbidden();
});

it('adds what was taken at the shop and what is running low to the dashboard', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ShopSale::sell($owner, $this->main, null, [['product' => $this->bar, 'quantity' => 2]], PaymentMethod::Cash);
    ShopSale::sellOnInvoice($owner, $this->main, $this->member, [['product' => $this->water, 'quantity' => 1]]);

    $today = CarbonImmutable::parse('2026-12-16');
    $dashboard = app(StaffDashboard::class);
    expect($dashboard->money($today, $today, null)['shop_net'])->toEqual(Money::of('240'))
        ->and($dashboard->sections($this->gym, $today, $today, null, true)['money']['products_running_low'])->toBe(1);

    Livewire::test(MoneyOverview::class)
        ->assertSee(['Taken at the shop', Money::of('240')->format(), 'Running low', '1 product to restock']);
});
