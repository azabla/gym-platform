<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoProgressSeeder;
use Database\Seeders\DemoTrainingSeeder;
use Illuminate\Support\Facades\Notification;

it('measures Abebe\'s first trainee weekly with a goal open and one reached, adds nothing when run again, and tells no member', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoTrainingSeeder::class);
    Notification::fake();
    $this->seed(DemoProgressSeeder::class);
    $this->seed(DemoProgressSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $goals = ProgressGoal::query()->get()->keyBy(fn (ProgressGoal $goal): string => $goal->measure->value);

    expect(Measurement::query()->count())->toBe(5)
        ->and(Measurement::query()->distinct()->count('member_id'))->toBe(1)
        ->and(Measurement::query()->whereNull('recorded_by_staff_id')->count())->toBe(1)
        ->and($goals[Measure::Weight->value]->reached_at)->toBeNull()
        ->and($goals[Measure::Waist->value]->reached_at)->not->toBeNull();

    Notification::assertNothingSent();
});
