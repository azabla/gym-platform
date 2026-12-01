<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoClassesSeeder;
use Database\Seeders\DemoVisitPackClassesSeeder;
use Illuminate\Support\Facades\Notification;

it('books a member on 10 Visits into a class once, holding one of their visits', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoClassesSeeder::class);
    $this->seed(DemoVisitPackClassesSeeder::class);
    $this->seed(DemoVisitPackClassesSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $packs = Membership::query()->whereHas('plan', fn ($query) => $query->where('name', '10 Visits'))->notCancelled()
        ->where('starts_on', '<=', '2026-12-01')->where('ends_on', '>=', '2026-12-01')->get();
    $booked = ClassBooking::query()->whereIn('member_id', $packs->pluck('member_id'))->whereNull('class_pass_id')->where('status', ClassBookingStatus::Booked)->get();

    expect($booked)->toHaveCount(1);
    $pack = $packs->firstWhere('member_id', $booked->sole()->member_id);
    expect(app(Visits::class)->heldOn($gym->timezone, $pack)[$pack->id])->toBe(1);
});
