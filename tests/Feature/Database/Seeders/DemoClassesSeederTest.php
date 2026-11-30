<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoClassesSeeder;
use Illuminate\Support\Facades\Notification;

it('puts Boxing and Yoga on Demo Gym\'s timetable with places booked and yesterday\'s attendance, once, telling no member', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    Notification::fake();
    $this->seed(DemoClassesSeeder::class);
    $this->seed(DemoClassesSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect(ClassType::query()->count())->toBe(2)
        ->and(ClassSchedule::query()->count())->toBe(5)
        ->and(ClassBooking::query()->where('status', ClassBookingStatus::Booked)->count())->toBeGreaterThan(0)
        ->and(ClassBooking::query()->where('status', ClassBookingStatus::Attended)->count())->toBe(3)
        ->and(ClassBooking::query()->where('status', ClassBookingStatus::NoShow)->count())->toBe(1);

    Notification::assertNothingSent();
});
