<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Invoice;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use Database\Seeders\DemoBillingSeeder;
use Database\Seeders\DemoGymSettingsSeeder;
use Illuminate\Support\Facades\Notification;

it('gives Bole Fitness its own numbers, no shop and an invoice to finish, once, telling nobody', function () {
    $this->seed();
    Notification::fake();
    $this->seed(DemoBillingSeeder::class);
    $this->seed(DemoGymSettingsSeeder::class);
    $this->seed(DemoGymSettingsSeeder::class);

    $demo = Organization::query()->where('slug', 'demo-gym')->sole();
    $gym = actingAsOrganization(Organization::query()->where('slug', 'bole-fitness')->sole());
    $packages = app(Packages::class);

    expect(GymRules::of($gym)->class_cancel_hours)->toBe(6)
        ->and(GymRules::of($gym)->membership_reminder_days)->toBe([10, 2])
        ->and(GymRules::of($demo)->class_cancel_hours)->toBe(2)
        ->and($packages->shows(Feature::Shop, $gym))->toBeFalse()
        ->and($packages->isFinishing(Feature::Invoices, $gym))->toBeTrue()
        ->and($packages->includes(Feature::Shop, $demo))->toBeTrue()
        ->and(Invoice::query()->count())->toBe(1);
    Notification::assertNothingSent();
});

it('leaves a database without Bole Fitness as it is', function () {
    $this->seed(DemoGymSettingsSeeder::class);

    expect(GymRules::query()->acrossOrganizations()->count())->toBe(0);
});
