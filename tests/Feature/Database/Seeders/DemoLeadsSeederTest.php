<?php

declare(strict_types=1);

use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoLeadsSeeder;
use Illuminate\Support\Facades\Notification;

it('adds a lead at each stage with a plan for trials, adds nothing when run again, and tells nobody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    Notification::fake();
    $this->seed(DemoLeadsSeeder::class);
    $this->seed(DemoLeadsSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect(Lead::query()->orderBy('id')->get()->map(fn (Lead $lead): LeadStatus => $lead->status)->all())
        ->toBe([LeadStatus::New, LeadStatus::Contacted, LeadStatus::Trial, LeadStatus::Joined, LeadStatus::Lost])
        ->and(Lead::query()->dueBy($gym->today())->pluck('full_name')->all())->toBe(['Selamawit Girma']);

    Notification::assertNothingSent();
});
