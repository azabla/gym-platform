<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Branches\Pages\EditBranch;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
});

it('lets an owner set a branch\'s opening float in the panel, logged as a money change', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(EditBranch::class, ['record' => $this->main->getRouteKey()])
        ->assertFormSet(['cash_float_amount' => '0.00'])
        ->fillForm(['cash_float_amount' => '500'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->main->fresh()->cashFloat()->equals(Money::of('500')))->toBeTrue();

    $logged = ActivityRecord::query()->where('action', ActivityAction::CashFloatSet)->sole();
    expect($logged->details['was_float'])->toBe('0.00 ETB')
        ->and($logged->details['float'])->toBe('500.00 ETB');
});

it('sets the float through the API for owners only', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $url = route('api.v1.organizations.branches.update', ['organization' => 'demo-gym', 'branch' => $this->main->id]);

    $this->patchJson($url, ['cash_float' => '750'])
        ->assertOk()
        ->assertJsonPath('data.cash_float.amount_minor', 75000);

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $this->patchJson($url, ['cash_float' => '0'])->assertForbidden();
    $this->patchJson($url, ['address' => 'Bole Road'])->assertOk();

    expect($this->main->fresh()->cashFloat()->equals(Money::of('750')))->toBeTrue();
});

it('keeps the float field from managers in the panel', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(EditBranch::class, ['record' => $this->main->getRouteKey()])
        ->assertFormFieldHidden('cash_float_amount');
});
