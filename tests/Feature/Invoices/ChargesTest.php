<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\Charge;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Charges\Pages\ListCharges;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym']);
    $this->main = Branch::factory()->for($this->gym)->create();
});

it('lets owners keep the price list, each price logged as a money change', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListCharges::class)
        ->callAction('create', ['name' => 'Locker for a month', 'price' => '300'])
        ->assertHasNoFormErrors();
    $locker = Charge::query()->sole();

    Livewire::test(ListCharges::class)
        ->callTableAction('change', $locker, ['name' => 'Locker for a month', 'price' => '350'])
        ->assertNotified('Charge saved.')
        ->callTableAction('archive', $locker);

    expect($locker->fresh()->price->equals(Money::of('350')))->toBeTrue()
        ->and($locker->fresh()->trashed())->toBeTrue()
        ->and(ActivityRecord::query()->where('action', ActivityAction::ChargePriced)->orderBy('id')->pluck('details')->map(fn (array $details): string => (string) $details['to'])->all())->toBe(['300.00 ETB', '350.00 ETB']);
});

it('lets those who raise invoices read the list, but only owners change it', function () {
    actingAsOrganization($this->gym);
    Charge::factory()->for($this->gym)->create(['name' => 'Towel', 'price' => Money::of('50')]);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->getJson(route('api.v1.organizations.charges.index', ['organization' => 'demo-gym']))
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Towel')
        ->assertJsonPath('data.0.price.amount_minor', 5000);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    Livewire::test(ListCharges::class)->assertActionHidden('create');

    actingAsStaff($this->gym, StaffRole::Trainer);
    $this->getJson(route('api.v1.organizations.charges.index', ['organization' => 'demo-gym']))->assertForbidden();
});
