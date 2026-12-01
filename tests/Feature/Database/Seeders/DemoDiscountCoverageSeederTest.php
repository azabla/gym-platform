<?php

declare(strict_types=1);

use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoDiscountCoverageSeeder;
use Illuminate\Support\Facades\Notification;

it('lets NEWYEAR cover training and the Student group class passes at Demo Gym, again and again', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoDiscountCoverageSeeder::class);
    $this->seed(DemoDiscountCoverageSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect(PromoCode::query()->where('code', 'NEWYEAR')->sole()->training_cover)->toBe(Coverage::All)
        ->and(DiscountGroup::query()->where('name', 'Student')->sole()->applies_to_class_passes)->toBeTrue();
});
