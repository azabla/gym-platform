<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\ClassPassTypes\ClassPassTypeResource;
use App\Filament\Staff\Resources\ClassPassTypes\Pages\CreateClassPassType;
use App\Filament\Staff\Resources\ClassPassTypes\Pages\EditClassPassType;
use App\Filament\Staff\Resources\ClassPassTypes\Pages\ListClassPassTypes;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main Branch']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole Branch']);
    $this->yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->tenClasses = ['name' => '10 classes', 'price' => '1,500', 'classes_count' => 10, 'valid_days' => 60];
});

it('lets a manager add a pass covering every class or chosen ones, logging its price', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(CreateClassPassType::class)
        ->fillForm($this->tenClasses)
        ->assertSee('150.00 ETB')
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateClassPassType::class)
        ->fillForm(['name' => 'Yoga drop-in', 'price' => '200', 'classes_count' => 1, 'valid_days' => 1, 'class_type_ids' => [$this->yoga->id], 'branch_ids' => [$this->bole->id]])
        ->call('create')
        ->assertHasNoFormErrors();

    $everyClass = ClassPassType::query()->where('name', '10 classes')->sole();
    $dropIn = ClassPassType::query()->where('name', 'Yoga drop-in')->sole();

    expect($everyClass->price)->toEqual(Money::of('1,500'))
        ->and($everyClass->limitedToClassTypeIds())->toBeNull()
        ->and($everyClass->limitedToBranchIds())->toBeNull()
        ->and($dropIn->limitedToClassTypeIds())->toBe([$this->yoga->id])
        ->and($dropIn->limitedToBranchIds())->toBe([$this->bole->id])
        ->and($dropIn->covers($this->yoga->id))->toBeTrue()
        ->and($dropIn->covers($this->boxing->id))->toBeFalse()
        ->and(ActivityRecord::query()->where('action', ActivityAction::ClassPassTypePriced)->count())->toBe(2);
});

it('refuses a name another pass has, and more classes or days than allowed', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ClassPassType::factory()->for($this->gym)->create(['name' => '10 Classes']);

    Livewire::test(CreateClassPassType::class)
        ->fillForm([...$this->tenClasses, 'classes_count' => 201, 'valid_days' => 367])
        ->call('create')
        ->assertHasFormErrors(['name', 'classes_count', 'valid_days']);
});

it('changes a pass\'s price and classes, and archives it', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $passType = ClassPassType::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    $passType->coverOnly($this->yoga);

    Livewire::test(EditClassPassType::class, ['record' => $passType->getRouteKey()])
        ->assertSchemaStateSet(['price' => '1500.00', 'class_type_ids' => [$this->yoga->id]])
        ->fillForm(['price' => '1,600', 'class_type_ids' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($passType->refresh()->price)->toEqual(Money::of('1,600'))
        ->and($passType->limitedToClassTypeIds())->toBeNull();

    Livewire::test(EditClassPassType::class, ['record' => $passType->getRouteKey()])
        ->callAction('archive');

    expect($passType->refresh()->trashed())->toBeTrue();
});

it('shows every staff member the passes, but lets only owners and managers change them', function () {
    $passType = ClassPassType::factory()->for($this->gym)->create();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    Livewire::test(ListClassPassTypes::class)
        ->assertCanSeeTableRecords([$passType])
        ->assertActionHidden('create');

    $this->get(ClassPassTypeResource::getUrl('edit', ['record' => $passType, 'tenant' => $this->gym]))->assertForbidden();
});

it('filters passes by branch, class covered and kind', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $everywhere = ClassPassType::factory()->for($this->gym)->create();
    $mainYogaDropIn = ClassPassType::factory()->for($this->gym)->dropIn()->create();
    $mainYogaDropIn->makeAvailableOnlyAt($this->main);
    $mainYogaDropIn->coverOnly($this->yoga);

    Livewire::test(ListClassPassTypes::class)
        ->filterTable('branch', $this->bole->id)
        ->assertCanSeeTableRecords([$everywhere])
        ->assertCanNotSeeTableRecords([$mainYogaDropIn])
        ->resetTableFilters()
        ->filterTable('class_type', $this->boxing->id)
        ->assertCanSeeTableRecords([$everywhere])
        ->assertCanNotSeeTableRecords([$mainYogaDropIn])
        ->resetTableFilters()
        ->filterTable('kind', 'drop_in')
        ->assertCanSeeTableRecords([$mainYogaDropIn])
        ->assertCanNotSeeTableRecords([$everywhere]);
});
