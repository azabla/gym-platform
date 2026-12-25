<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoTrainingSeeder;
use Illuminate\Support\Facades\Notification;

it('sells Demo Gym personal training with sessions done, missed, booked and asked for, once, telling no member', function (string $today) {
    $this->travelTo(CarbonImmutable::parse("{$today} 10:00", 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    Notification::fake();
    $this->seed(DemoTrainingSeeder::class);
    $this->seed(DemoTrainingSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect(TrainingPackage::query()->count())->toBe(2)
        ->and(TrainerRate::query()->count())->toBe(2)
        ->and(TrainerHour::query()->count())->toBe(12)
        ->and(TrainerTimeOff::query()->count())->toBe(1)
        ->and(TrainingPack::query()->count())->toBe(4)
        ->and(TrainingPack::query()->where('sold_in_app', true)->count())->toBe(1)
        ->and(Payment::query()->whereNotNull('training_pack_id')->count())->toBe(4)
        ->and(TrainingSession::query()->where('status', TrainingSessionStatus::Done)->whereNotNull('earned_minor')->count())->toBe(6)
        ->and(TrainingSession::query()->where('status', TrainingSessionStatus::NoShow)->count())->toBe(3)
        ->and(TrainingSession::query()->where('status', TrainingSessionStatus::Booked)->count())->toBe(3)
        ->and(TrainingSession::query()->where('status', TrainingSessionStatus::Requested)->count())->toBe(1);

    Notification::assertNothingSent();
})->with(['Tuesday' => '2026-12-01', 'Friday' => '2026-12-04', 'Saturday' => '2026-12-05']);
