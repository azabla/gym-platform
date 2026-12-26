<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassPassStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Enums\GymBillStatus;
use App\Domains\PlatformBilling\GymBills;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use Database\Seeders\DemoBillingSeeder;
use Database\Seeders\DemoPackagesSeeder;
use Illuminate\Support\Facades\Notification;

it('moves a small gym to a smaller plan with a class pass still in use, once, telling nobody', function () {
    $this->seed();
    Notification::fake();
    $this->seed(DemoBillingSeeder::class);
    $this->seed(DemoPackagesSeeder::class);
    $this->seed(DemoPackagesSeeder::class);

    $demo = Organization::query()->where('slug', 'demo-gym')->sole();
    $gym = actingAsOrganization(Organization::query()->where('slug', 'adama-fitness')->sole());
    $packages = app(Packages::class);

    expect($packages->of($gym)->planName)->toBe('Starter')
        ->and($packages->isFinishing(Feature::Classes, $gym))->toBeTrue()
        ->and($packages->shows(Feature::Training, $gym))->toBeFalse()
        ->and($packages->of($demo)->features)->toBe(Feature::cases())
        ->and(app(GymBills::class)->statusOf($gym))->toBe(GymBillStatus::PaidUp)
        ->and(ClassPass::query()->sole()->statusOn($gym->today()))->toBe(ClassPassStatus::Active)
        ->and(ClassBooking::query()->count())->toBe(1);
    Notification::assertNothingSent();
});

it('leaves a database from before the plans differed as it is', function () {
    PlatformPlan::factory()->create(['name' => 'Starter']);

    $this->seed(DemoPackagesSeeder::class);

    expect(Organization::query()->where('slug', 'adama-fitness')->exists())->toBeFalse();
});
