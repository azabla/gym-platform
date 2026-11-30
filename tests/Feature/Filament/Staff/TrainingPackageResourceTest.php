<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\Pages\CreateTrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\Pages\EditTrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\Pages\ListTrainingPackages;
use App\Filament\Staff\Resources\TrainingPackages\TrainingPackageResource;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main Branch']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole Branch']);
    $this->tenSessions = ['name' => '10 sessions', 'price' => '6,000', 'sessions_count' => 10, 'valid_days' => 60];
});

it('lets a manager add a package sold at every branch, or only at some, logging its price', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(CreateTrainingPackage::class)
        ->fillForm($this->tenSessions)
        ->assertSee('600.00 ETB')
        ->call('create')
        ->assertHasNoFormErrors();

    Livewire::test(CreateTrainingPackage::class)
        ->fillForm([...$this->tenSessions, 'name' => 'Bole 5 sessions', 'sessions_count' => 5, 'branch_ids' => [$this->bole->id]])
        ->call('create')
        ->assertHasNoFormErrors();

    $everywhere = TrainingPackage::query()->where('name', '10 sessions')->sole();

    expect($everywhere->price)->toEqual(Money::of('6,000'))
        ->and($everywhere->sessions_count)->toBe(10)
        ->and($everywhere->valid_days)->toBe(60)
        ->and($everywhere->limitedToBranchIds())->toBeNull()
        ->and(TrainingPackage::query()->where('name', 'Bole 5 sessions')->sole()->limitedToBranchIds())->toBe([$this->bole->id])
        ->and(ActivityRecord::query()->where('action', ActivityAction::TrainingPackagePriced)->count())->toBe(2);
});

it('refuses a name another package has, and more sessions or days than allowed', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    TrainingPackage::factory()->for($this->gym)->create(['name' => '10 Sessions']);

    Livewire::test(CreateTrainingPackage::class)
        ->fillForm([...$this->tenSessions, 'sessions_count' => 201, 'valid_days' => 367])
        ->call('create')
        ->assertHasFormErrors(['name', 'sessions_count', 'valid_days']);
});

it('changes a package\'s price for future sales and archives it', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $package = TrainingPackage::factory()->for($this->gym)->create(['price' => Money::of('6,000')]);

    Livewire::test(EditTrainingPackage::class, ['record' => $package->getRouteKey()])
        ->assertSchemaStateSet(['price' => '6000.00'])
        ->fillForm(['price' => '6,500'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($package->refresh()->price)->toEqual(Money::of('6,500'));

    Livewire::test(EditTrainingPackage::class, ['record' => $package->getRouteKey()])
        ->callAction('archive');

    expect($package->refresh()->trashed())->toBeTrue();
});

it('shows every staff member the packages, but lets only owners and managers change them', function () {
    $package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions']);
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);

    Livewire::test(ListTrainingPackages::class)
        ->assertCanSeeTableRecords([$package])
        ->assertActionHidden('create');

    $this->get(TrainingPackageResource::getUrl('edit', ['record' => $package, 'tenant' => $this->gym]))->assertForbidden();
});

it('keeps a manager limited to a branch to packages sold only there', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);
    $everywhere = TrainingPackage::factory()->for($this->gym)->create();

    $this->get(TrainingPackageResource::getUrl('edit', ['record' => $everywhere, 'tenant' => $this->gym]))->assertForbidden();

    Livewire::test(CreateTrainingPackage::class)
        ->fillForm([...$this->tenSessions, 'branch_ids' => []])
        ->call('create')
        ->assertHasFormErrors(['branch_ids']);
});

it('filters packages by the branch they are sold at', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $everywhere = TrainingPackage::factory()->for($this->gym)->create();
    $mainOnly = TrainingPackage::factory()->for($this->gym)->create();
    $mainOnly->makeAvailableOnlyAt($this->main);

    Livewire::test(ListTrainingPackages::class)
        ->filterTable('branch', $this->bole->id)
        ->assertCanSeeTableRecords([$everywhere])
        ->assertCanNotSeeTableRecords([$mainOnly]);
});
