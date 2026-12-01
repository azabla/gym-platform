<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\Organization;
use App\Insights\OfferResults;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoOfferResultsSeeder;
use Database\Seeders\DemoOfferSeeder;
use Illuminate\Support\Facades\Notification;

it('brings two members back with "Win back" once, so the offer has results', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoOfferSeeder::class);
    $this->seed(DemoOfferResultsSeeder::class);
    $this->seed(DemoOfferResultsSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $winBack = collect(app(OfferResults::class)->of($gym, 3, null))->firstWhere('name', 'Win back');

    expect($winBack['used'])->toBe(2)
        ->and($winBack['taken']->isPositive())->toBeTrue()
        ->and($winBack['taken']->isLessThan($winBack['sold_for']))->toBeTrue();
});
