<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoHolidaySeeder;
use Illuminate\Support\Facades\Notification;

it('closes Demo Gym\'s branches for the next Timket, once', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoHolidaySeeder::class);
    $this->seed(DemoHolidaySeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect(BranchClosure::query()->pluck('starts_on')->map(fn ($day): string => $day->toDateString())->unique()->all())->toBe(['2027-01-19'])
        ->and(BranchClosure::query()->count())->toBe(2);
});
