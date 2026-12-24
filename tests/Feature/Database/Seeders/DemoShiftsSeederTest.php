<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\Organization;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Domains\Shifts\Standings\StaffHours;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoShiftsSeeder;
use Illuminate\Support\Facades\Notification;

it('has a week with someone late, a shift missed and a clock-out forgotten, adds nothing when run again, and tells nobody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    Notification::fake();
    $this->seed(DemoShiftsSeeder::class);
    $this->seed(DemoShiftsSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $names = $gym->staff()->with('user')->get()->mapWithKeys(fn ($staff): array => [$staff->id => $staff->user->name]);
    $hours = collect(StaffHours::between($gym, CarbonImmutable::parse('2026-12-01'), $gym->today(), null, CarbonImmutable::now()))
        ->mapWithKeys(fn ($worked, int $id): array => [$names[$id] => [$worked->shifts, $worked->timesLate, $worked->missed, $worked->extraMinutes, $worked->toCheck]]);

    expect($hours->all())->toEqual(['Demo Receptionist' => [5, 1, 0, 0, 1], 'Marta Haile' => [5, 0, 1, 150, 0]])
        ->and(Shift::query()->where('starts_at', '>', now())->exists())->toBeTrue()
        // Nobody is called late today: no screen shows the code any more.
        ->and(ClockInScreen::query()->working()->exists())->toBeFalse()
        ->and(ShiftStandings::lateNow($gym, null, CarbonImmutable::now()))->toBeEmpty();
    Notification::assertNothingSent();
});
