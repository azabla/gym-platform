<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\ShiftSwap;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShiftRequestsSeeder;
use Database\Seeders\DemoShiftsSeeder;
use Illuminate\Support\Facades\Notification;

it('has time off and swaps to answer, adds nothing when run again, and tells nobody', function (string $today) {
    $this->travelTo(CarbonImmutable::parse($today, 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoShiftsSeeder::class);
    Notification::fake();
    $this->seed(DemoShiftRequestsSeeder::class);
    $this->seed(DemoShiftRequestsSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $owner = Staff::query()->whereRelation('user', 'email', 'owner@demo-gym.test')->sole();

    expect(LeaveRequest::query()->toAnswerBy($owner)->waiting()->count())->toBe(1)
        ->and(LeaveDay::query()->count())->toBe(4)
        ->and(ShiftSwap::query()->open(CarbonImmutable::now())->count())->toBe(3)
        ->and(ShiftSwap::query()->waitingFor($owner, CarbonImmutable::now())->count())->toBe(1);
    Notification::assertNothingSent();
})->with(['a Thursday' => '2026-12-24 10:00', 'a Sunday' => '2026-12-27 10:00']);
