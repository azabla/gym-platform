<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Products\Pages\ListProducts;
use App\Filament\Staff\Resources\Stock\Pages\ListStock;
use App\Filament\Staff\Resources\StockMovements\Pages\ListStockMovements;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->water = Product::factory()->for($this->gym)->create(['name' => 'Water 500 ml', 'low_stock_at' => 5]);
    $this->bar = Product::factory()->for($this->gym)->create(['name' => 'Protein bar', 'low_stock_at' => 2]);
});

it('lets owners add and change products, with a cost and a low-stock level', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListProducts::class)
        ->callAction('create', ['name' => 'Chips', 'price' => '40', 'cost' => '25', 'low_stock_at' => 3])
        ->assertHasNoActionErrors()
        ->callAction('create', ['name' => 'Free', 'price' => '0', 'low_stock_at' => 3])
        ->assertHasActionErrors(['price']);

    $chips = Product::query()->where('name', 'Chips')->sole();
    expect($chips->price)->toEqual(Money::of('40'))
        ->and($chips->cost())->toEqual(Money::of('25'));

    Livewire::test(ListProducts::class)
        ->callTableAction('change', $chips, ['name' => 'Chips', 'price' => '45', 'cost' => null, 'low_stock_at' => 4])
        ->assertHasNoTableActionErrors();

    expect($chips->refresh()->price)->toEqual(Money::of('45'))
        ->and($chips->cost_minor)->toBeNull();

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    Livewire::test(ListProducts::class)->assertActionHidden('create');
});

it('shows each product\'s stock at the staff member\'s branches, receives a delivery and counts', function () {
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main, $this->bole);
    StockMovement::receive($manager, $this->bole, [['product' => $this->bar, 'quantity' => 1]]);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ListStock::class)
        ->callAction('receive', ['branch_id' => $this->main->id, 'lines' => [['product_id' => $this->water->id, 'quantity' => 24]], 'note' => 'From Moha'])
        ->assertHasNoActionErrors()
        ->assertSee(['At Main', 'At Bole'])
        ->callTableAction('count', $this->water, ['branch_id' => $this->main->id, 'counted' => 22, 'note' => 'Two broken'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Counted 22: 2 missing.')
        ->filterTable('low', true)
        ->assertCanSeeTableRecords([$this->bar])
        ->assertCanNotSeeTableRecords([$this->water]);
    $undoRepeaterFake();

    expect(StockMovement::levelOf($this->water, $this->main))->toBe(22);

    Livewire::test(ListStockMovements::class)
        ->filterTable('product', $this->water->id)
        ->assertCanSeeTableRecords(StockMovement::query()->where('product_id', $this->water->id)->get())
        ->assertSee(['+24', '-2', 'Two broken']);
});

it('lets receptionists receive but not count, only at their branches, and accountants only look', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    StockMovement::receive($owner, $this->bole, [['product' => $this->water, 'quantity' => 9]]);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $undoRepeaterFake = Repeater::fake();
    Livewire::test(ListStock::class)
        ->assertTableActionHidden('count', $this->water)
        ->assertDontSee('At Bole')
        ->callAction('receive', ['branch_id' => $this->bole->id, 'lines' => [['product_id' => $this->water->id, 'quantity' => 5]]])
        ->assertHasActionErrors(['branch_id']);
    $undoRepeaterFake();

    Livewire::test(ListStockMovements::class)->assertCountTableRecords(0);

    actingAsStaffInPanel($this->gym, StaffRole::Accountant, $this->main);
    Livewire::test(ListStock::class)
        ->assertActionHidden('receive')
        ->assertTableActionHidden('count', $this->water);
});
