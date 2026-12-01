<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoClassesSeeder;
use Database\Seeders\DemoClassPassesSeeder;
use Illuminate\Support\Facades\Notification;

it('sells class passes at Demo Gym, with one member booking Yoga on a pass, once, telling no member', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoClassesSeeder::class);
    Notification::fake();
    $this->seed(DemoClassPassesSeeder::class);
    $this->seed(DemoClassPassesSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $pass = ClassPass::query()->sole();

    expect(ClassPassType::query()->count())->toBe(2)
        ->and(Payment::balanceOf($pass)->balanceDue->toDecimal())->toBe('750.00')
        ->and(ClassBooking::query()->where('class_pass_id', $pass->id)->count())->toBe(1);

    Notification::assertNothingSent();
});
