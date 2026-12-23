<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoReferralsSeeder;
use Illuminate\Support\Facades\Notification;

it('turns refer a friend on with three friends of a member, adds nothing when run again, and tells nobody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    Notification::fake();
    $this->seed(DemoReferralsSeeder::class);
    $this->seed(DemoReferralsSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $tigist = Member::query()->where('phone', '+251922345678')->sole();

    expect(ReferralTerms::of($gym)->only(['reward', 'welcome']))->toBe(['reward' => '300', 'welcome' => '10%'])
        ->and(Referrals::countsFor($tigist))->toBe(['sent' => 3, 'joined' => 1, 'rewarded' => 1])
        ->and(PromoCode::query()->whereNotNull('referred_member_id')->count())->toBe(3);

    Notification::assertNothingSent();
});
