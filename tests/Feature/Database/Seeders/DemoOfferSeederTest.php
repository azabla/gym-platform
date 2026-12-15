<?php

declare(strict_types=1);

use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoOfferSeeder;
use Illuminate\Support\Facades\Notification;

it('gives Demo Gym\'s members to win back one offer once, each their own code, and schedules the New Year offer and an offer for an audience once', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoOfferSeeder::class);
    $given = PromoCode::query()->acrossOrganizations()->where('offer', 'Win back')->count();
    $this->seed(DemoOfferSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect($given)->toBeGreaterThan(0)
        ->and(PromoCode::query()->where('offer', 'Win back')->count())->toBe($given)
        ->and(PromoCode::query()->where('offer', 'Win back')->distinct()->count('member_id'))->toBe($given);

    $scheduled = ScheduledOffer::query()->where('offer', 'New Year')->sole();
    expect(ScheduledOffer::query()->where('offer', 'Come back')->sole()->audience?->name)->toBe('To win back at Main')
        ->and(RepeatingOffer::query()->sole()->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2027-01-01 09:00');
    expect($scheduled->offer)->toBe('New Year')
        ->and($scheduled->isScheduled())->toBeTrue()
        ->and($scheduled->givenOn()->toDateString())->toBe('2026-12-07')
        ->and($scheduled->members()->count())->toBeGreaterThan(0);
});
