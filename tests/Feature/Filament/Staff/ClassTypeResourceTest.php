<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassType;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Resources\ClassTypes\ClassTypeResource;
use App\Filament\Staff\Resources\ClassTypes\Pages\CreateClassType;
use App\Filament\Staff\Resources\ClassTypes\Pages\EditClassType;
use App\Filament\Staff\Resources\ClassTypes\Pages\ListClassTypes;
use App\Filament\Staff\Resources\Plans\Pages\EditPlan;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    Branch::factory()->for($this->gym)->create();
    $this->monthly = Plan::factory()->for($this->gym)->create(['name' => 'Monthly']);
    $this->premium = Plan::factory()->for($this->gym)->create(['name' => 'Premium']);
});

it('adds a class in every plan, and one only in chosen plans', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(CreateClassType::class)
        ->fillForm(['name' => 'Aerobics', 'in_every_plan' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateClassType::class)
        ->fillForm(['name' => 'Boxing', 'in_every_plan' => false, 'plan_ids' => [$this->premium->id]])
        ->call('create')
        ->assertHasNoFormErrors();

    $aerobics = ClassType::query()->where('name', 'Aerobics')->sole();
    $boxing = ClassType::query()->where('name', 'Boxing')->sole();

    expect($aerobics->isInPlan($this->monthly->id))->toBeTrue()
        ->and($boxing->isInPlan($this->premium->id))->toBeTrue()
        ->and($boxing->isInPlan($this->monthly->id))->toBeFalse();

    Livewire::test(ListClassTypes::class)
        ->assertSee(['Every plan', 'Premium'])
        ->filterTable('in_every_plan', false)
        ->assertCanSeeTableRecords([$boxing])
        ->assertCanNotSeeTableRecords([$aerobics]);
});

it('refuses a name another class has, and a class in chosen plans with none chosen', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);

    Livewire::test(CreateClassType::class)
        ->fillForm(['name' => 'YOGA', 'in_every_plan' => false, 'plan_ids' => []])
        ->call('create')
        ->assertHasFormErrors(['name', 'plan_ids']);
});

it('sets the classes a plan includes from the plan\'s form', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $boxing->includeOnlyIn($this->premium);
    ClassType::factory()->for($this->gym)->create(['name' => 'Aerobics']);

    Livewire::test(EditPlan::class, ['record' => $this->monthly->getRouteKey()])
        ->assertSchemaStateSet(['class_type_ids' => []])
        ->assertSee('Aerobics')
        ->fillForm(['class_type_ids' => [$boxing->id]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($boxing->refresh()->isInPlan($this->monthly->id))->toBeTrue()
        ->and($boxing->isInPlan($this->premium->id))->toBeTrue();

    Livewire::test(EditPlan::class, ['record' => $this->premium->getRouteKey()])
        ->assertSchemaStateSet(['class_type_ids' => [$boxing->id]])
        ->fillForm(['class_type_ids' => []])
        ->call('save');

    expect($boxing->isInPlan($this->premium->id))->toBeFalse();
});

it('shows every staff member the classes, but lets only owners and managers change them', function () {
    $yoga = ClassType::factory()->for($this->gym)->create();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    Livewire::test(ListClassTypes::class)
        ->assertCanSeeTableRecords([$yoga])
        ->assertActionHidden('create');

    $this->get(ClassTypeResource::getUrl('edit', ['record' => $yoga, 'tenant' => $this->gym]))->assertForbidden();

    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(EditClassType::class, ['record' => $yoga->getRouteKey()])->callAction('archive');

    expect($yoga->refresh()->trashed())->toBeTrue();
});
