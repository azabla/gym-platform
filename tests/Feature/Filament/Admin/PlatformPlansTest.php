<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Filament\Admin\Resources\PlatformPlans\Pages\CreatePlatformPlan;
use App\Filament\Admin\Resources\PlatformPlans\Pages\EditPlatformPlan;
use App\Filament\Admin\Resources\PlatformPlans\Pages\ListPlatformPlans;
use App\Filament\Admin\Resources\PlatformPlans\PlatformPlanResource;
use Livewire\Livewire;

it('adds a plan, showing what a gym pays as it is filled in', function () {
    actingAsPlatformAdminInPanel();

    Livewire::test(CreatePlatformPlan::class)
        ->fillForm([
            'name' => 'Standard',
            'monthly_price' => '2,000',
            'extra_branch_price' => '500',
            'discount_3_months' => 0,
            'discount_6_months' => 5,
            'discount_12_months' => 10,
        ])
        ->assertSee('1 branch, 1 month: 2,000.00 ETB')
        ->assertSee('3 branches, 12 months: 32,400.00 ETB')
        ->call('create')
        ->assertHasNoFormErrors();

    $plan = PlatformPlan::query()->sole();

    expect($plan->name)->toBe('Standard')
        ->and($plan->monthly_price->toDecimal())->toBe('2000.00')
        ->and($plan->extra_branch_price->toDecimal())->toBe('500.00')
        ->and($plan->discountFor(12))->toBe(10)
        ->and($plan->discountFor(1))->toBe(0);
});

it('refuses a name another plan has, a discount over 50% and a price that isn\'t money', function () {
    actingAsPlatformAdminInPanel();
    PlatformPlan::factory()->create(['name' => 'Standard']);

    Livewire::test(CreatePlatformPlan::class)
        ->fillForm(['name' => 'standard', 'monthly_price' => 'two thousand', 'extra_branch_price' => '0', 'discount_12_months' => 60])
        ->call('create')
        ->assertHasFormErrors(['name', 'monthly_price', 'discount_12_months']);

    expect(PlatformPlan::query()->count())->toBe(1);
});

it('changes a plan\'s prices', function () {
    actingAsPlatformAdminInPanel();
    $plan = PlatformPlan::factory()->create(['name' => 'Standard']);

    Livewire::test(EditPlatformPlan::class, ['record' => $plan->getRouteKey()])
        ->assertSchemaStateSet(['monthly_price' => '2000.00'])
        ->fillForm(['monthly_price' => '2,500'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->refresh()->monthly_price->toDecimal())->toBe('2500.00');
});

it('retires a plan and offers it again, and filters by status', function () {
    actingAsPlatformAdminInPanel();
    $standard = PlatformPlan::factory()->create(['name' => 'Standard']);
    $old = PlatformPlan::factory()->retired()->create(['name' => 'Old']);

    Livewire::test(ListPlatformPlans::class)
        ->callTableAction('retire', $standard)
        ->assertNotified('Plan retired.')
        ->callTableAction('offerAgain', $old)
        ->assertNotified('Plan offered again.')
        ->filterTable('status', 'retired')
        ->assertCanSeeTableRecords([$standard])
        ->assertCanNotSeeTableRecords([$old]);

    expect(PlatformPlan::query()->offered()->pluck('name')->all())->toBe(['Old']);
});

it('says what a plan includes, with every feature ticked to start with', function () {
    actingAsPlatformAdminInPanel();

    Livewire::test(CreatePlatformPlan::class)
        ->assertSchemaStateSet(['features' => array_column(Feature::cases(), 'value'), 'most_members' => null])
        ->fillForm([
            'name' => 'Starter',
            'monthly_price' => '1,500',
            'extra_branch_price' => '0',
            'features' => ['leads', 'classes'],
            'most_members' => 300,
            'most_branches' => 1,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $plan = PlatformPlan::query()->sole();

    expect($plan->features())->toBe([Feature::Classes, Feature::Leads])
        ->and($plan->limitOf(Limit::Members))->toBe(300)
        ->and($plan->limitOf(Limit::Branches))->toBe(1)
        ->and($plan->limitOf(Limit::Staff))->toBeNull();

    Livewire::test(ListPlatformPlans::class)
        ->assertSee('2 of 11 features')
        ->assertSee('300 members · 1 branch');
});

it('refuses a limit below one', function () {
    actingAsPlatformAdminInPanel();

    Livewire::test(CreatePlatformPlan::class)
        ->fillForm(['name' => 'Starter', 'monthly_price' => '1,500', 'most_members' => 0])
        ->call('create')
        ->assertHasFormErrors(['most_members']);
});

it('gives a plan with gyms on it more, but takes nothing away', function () {
    actingAsPlatformAdminInPanel();
    $plan = PlatformPlan::factory()->including([Feature::Classes, Feature::Leads], [Limit::Members->value => 300])->create();
    GymSubscription::factory()->create(['platform_plan_id' => $plan->id]);

    Livewire::test(EditPlatformPlan::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['features' => ['classes'], 'most_members' => 200, 'most_staff' => 5])
        ->call('save')
        ->assertNotified('1 gym is on this plan and would lose: Leads and trials, Members with a running membership, Staff. A plan in use can be given more, never less. Retire it and add a smaller plan instead.');

    expect($plan->refresh()->features())->toBe([Feature::Classes, Feature::Leads])
        ->and($plan->most_members)->toBe(300);

    Livewire::test(EditPlatformPlan::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['features' => ['classes', 'leads', 'shop'], 'most_members' => 400])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->refresh()->features())->toBe([Feature::Classes, Feature::Shop, Feature::Leads])
        ->and($plan->most_members)->toBe(400);
});

it('takes away from a plan no gym is on', function () {
    actingAsPlatformAdminInPanel();
    $plan = PlatformPlan::factory()->create();

    Livewire::test(EditPlatformPlan::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['features' => [], 'most_staff' => 5])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->refresh()->features())->toBe([])
        ->and($plan->most_staff)->toBe(5);
});

it('is for platform admins only', function () {
    $gym = Organization::factory()->create();
    actingAsStaffInPanel($gym, StaffRole::Owner);

    $this->get(PlatformPlanResource::getUrl('index', panel: 'admin'))->assertRedirect();
});
