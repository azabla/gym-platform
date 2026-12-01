<?php

declare(strict_types=1);

use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoMemberCodeSeeder;
use Illuminate\Support\Facades\Notification;

it('gives Tigist a code of her own at Demo Gym once', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoMemberCodeSeeder::class);
    $this->seed(DemoMemberCodeSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    $code = PromoCode::query()->whereNotNull('member_id')->sole();
    expect($code->member?->phone)->toBe('+251922345678')
        ->and($code->discount)->toBe('15%')
        ->and($code->ends_on?->toDateString())->toBe('2026-12-31');
});
