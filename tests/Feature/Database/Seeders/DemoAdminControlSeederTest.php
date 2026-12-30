<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use Database\Seeders\DemoAdminControlSeeder;
use Database\Seeders\DemoAdminSafetySeeder;
use Database\Seeders\DemoPackagesSeeder;
use Illuminate\Support\Facades\Notification;

it('adds a support admin and a gym with a free extra and a paid one, once, messaging nobody', function () {
    Organization::factory()->create(['slug' => 'demo-gym']);
    $this->seed(DemoAdminSafetySeeder::class);
    Notification::fake();
    $this->seed(DemoPackagesSeeder::class);
    $this->seed(DemoAdminControlSeeder::class);
    $this->seed(DemoAdminControlSeeder::class);

    $gym = Organization::query()->where('slug', 'jimma-fitness')->firstOrFail();
    $helper = User::query()->where('email', 'helper@platform.test')->firstOrFail();

    expect($helper->is_platform_admin)->toBeTrue()
        ->and($helper->isFullPlatformAdmin())->toBeFalse()
        ->and(GymExtra::query()->acrossOrganizations()->count())->toBe(2)
        ->and(app(Packages::class)->includes(Feature::Insights, $gym))->toBeTrue()
        ->and(app(Packages::class)->of($gym)->limitOf(Limit::Members))->toBe(200)
        ->and(GymSubscription::of($gym)->chargeNow()->total->toDecimal())->toBe('1800.00')
        ->and(app(Packages::class)->of($gym)->limitOf(Limit::Sms))->toBe(200)
        ->and(app(Packages::class)->countOf(Limit::Sms, $gym))->toBe(172);
    Notification::assertNothingSent();
});
