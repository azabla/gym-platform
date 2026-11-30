<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoDeskSeeder;
use Illuminate\Support\Facades\Notification;

it('sells the Day Pass to walk-ins, lets two in and turns a lapsed member away, once', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoDeskSeeder::class);
    $this->seed(DemoDeskSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $startOfToday = CarbonImmutable::parse($gym->today()->toDateString(), $gym->timezone)->utc();

    expect(Plan::query()->where('name', 'Day Pass')->sole()->sold_to_walk_ins)->toBeTrue()
        ->and(CheckIn::query()->whereHas('member', fn ($query) => $query->whereIn('full_name', ['Mekdes Haile', 'Robel Getachew']))->whereNull('reason_code')->count())->toBe(2)
        ->and(CheckIn::query()->where('checked_in_at', '>=', $startOfToday)->whereNotNull('reason_code')->whereHas('member', fn ($query) => $query->where('full_name', 'Lidya Negash'))->count())->toBe(2);
});
