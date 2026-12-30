<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Notifications\DaysChangedForYou;
use App\Notifications\MessageText;
use App\Notifications\SomeoneIsLate;
use App\Notifications\WeekChangedForYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // Monday, an hour before the first shift of the day.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 05:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->owner->user->update(['name' => 'Sara']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana']);
    ClockInScreen::setUp($this->main, 'Front desk tablet', $this->owner);

    $this->at = fn (string $time, string $day = '2026-12-07'): CarbonImmutable => CarbonImmutable::parse("{$day} {$time}", 'Africa/Addis_Ababa');
    $this->shiftOf = fn (Staff $staff, string $from, string $until): Shift => Shift::factory()->create([
        'staff_id' => $staff->id, 'branch_id' => $this->main->id, 'day' => '2026-12-07',
        'starts_at' => ($this->at)($from)->utc(), 'ends_at' => ($this->at)($until)->utc(),
    ]);
    $this->cameAt = fn (Staff $staff, string $time): ClockIn => ClockIn::factory()->create([
        'staff_id' => $staff->id, 'branch_id' => $this->main->id, 'clocked_in_at' => ($this->at)($time)->utc(), 'clocked_out_at' => null,
    ]);
    // What someone was told, as their inbox shows it in English.
    $this->told = fn (Staff $staff, string $class): array => Notification::sent($staff, $class)
        ->map(fn ($message): string => MessageText::forStaff($message->databaseType($staff), 'body', $message->toArray($staff)['details'], 'en'))->values()->all();
    $this->setWeek = fn (array $weekdays, ?Staff $by = null) => StaffHour::setFor(
        $this->hana,
        array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00'], $weekdays),
        $by ?? $this->owner,
        CarbonImmutable::now(),
    );
});

it('tells someone their week was changed by someone else, once it really changed', function () {
    ($this->setWeek)([2, 3]);
    ($this->setWeek)([2, 3]);
    ($this->setWeek)([2], $this->hana);
    ($this->setWeek)([]);

    expect(($this->told)($this->hana, WeekChangedForYou::class))->toBe([
        'Sara changed your weekly shifts. The next one is on 8 December 2026, 06:00 to 14:00 at Main.',
        'Sara changed your weekly shifts. You have none in the next four weeks.',
    ]);
    Notification::assertNotSentTo($this->owner, WeekChangedForYou::class);
});

it('tells someone what they work on a day that someone else changed', function () {
    ($this->setWeek)([2]);
    $tuesday = CarbonImmutable::parse('2026-12-08');
    $setDay = fn (array $hours, Staff $by) => Shift::setDay($this->hana, $tuesday, array_map(fn (array $one): array => ['branch_id' => $one[2]->id, 'starts_at' => $one[0], 'ends_at' => $one[1]], $hours), null, $by, CarbonImmutable::now());

    $setDay([['08:00', '12:00', $this->bole]], $this->owner);
    $setDay([['08:00', '12:00', $this->bole]], $this->owner);
    $setDay([['08:00', '12:00', $this->bole], ['13:00', '15:00', $this->main]], $this->owner);
    $setDay([['13:00', '15:00', $this->main]], $this->hana);
    Shift::query()->onTheRota()->onDays($tuesday, $tuesday)->sole()->undoChange($this->owner, CarbonImmutable::now());
    $setDay([], $this->owner);

    expect(($this->told)($this->hana, DaysChangedForYou::class))->toBe([
        'Sara changed your day on 8 December 2026. You work 08:00 to 12:00 at Bole.',
        'Sara changed your day on 8 December 2026. You have 2 shifts, the first 08:00 to 12:00 at Bole.',
        'Sara changed your day on 8 December 2026. You work 06:00 to 14:00 at Main.',
        'Sara changed your day on 8 December 2026. You aren\'t working.',
    ]);
});

it('tells someone of time off from today on, not of days that have passed', function () {
    ($this->setWeek)([1, 2, 3]);
    $day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date);
    $now = CarbonImmutable::now();

    StaffTimeOff::add($this->hana, $day('2026-12-01'), $day('2026-12-02'), 'Sick', $this->owner, $now);
    $timeOff = StaffTimeOff::add($this->hana, $day('2026-12-05'), $day('2026-12-09'), 'Sick', $this->owner, $now);
    $timeOff->remove($this->owner, $now);
    StaffTimeOff::add($this->hana, $day('2027-03-01'), $day('2027-03-02'), 'Leave', $this->owner, $now)->remove($this->owner, $now);

    expect(($this->told)($this->hana, DaysChangedForYou::class))->toBe([
        'Sara changed your shifts from 7 December 2026 to 9 December 2026. You aren\'t working on those days.',
        'Sara changed your shifts from 7 December 2026 to 9 December 2026. You have 3 shifts on those days.',
        'Sara changed your shifts from 1 March 2027 to 2 March 2027. You aren\'t working on those days.',
    ]);
});

it('tells the branch\'s owners and managers who is late, once a shift, and never the person', function () {
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $atBole = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $atBole->assignToBranches($this->bole);
    $selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    ($this->shiftOf)($this->hana, '06:00', '14:00');
    ($this->shiftOf)($manager, '06:00', '14:00');
    ($this->shiftOf)($selam, '06:00', '14:00');
    ($this->cameAt)($selam, '05:55');

    $this->travelTo(($this->at)('06:10'));
    $this->artisan('shifts:tell-who-is-late')->expectsOutput('Told of 0 late.');
    $this->travelTo(($this->at)('06:15'));
    $this->artisan('shifts:tell-who-is-late')->expectsOutput('Told of 2 late.');
    $this->artisan('shifts:tell-who-is-late')->expectsOutput('Told of 0 late.');

    expect(($this->told)($manager, SomeoneIsLate::class))->toBe(['Hana hasn\'t clocked in at Main. The shift started at 06:00.']);
    Notification::assertSentToTimes($this->owner, SomeoneIsLate::class, 2);
    Notification::assertNotSentTo([$atBole, $this->hana, $selam], SomeoneIsLate::class);
});

it('says nobody is late where no screen shows a code, once archived, or at a paused gym', function (Closure $given) {
    ($this->shiftOf)($this->hana, '06:00', '14:00');
    $given->call($this);
    $this->travelTo(($this->at)('06:15'));

    $this->artisan('shifts:tell-who-is-late');

    Notification::assertNothingSentTo($this->owner);
})->with([
    'no screen' => fn () => ClockInScreen::query()->firstOrFail()->remove(CarbonImmutable::now()),
    'archived' => function () {
        $this->travelTo(($this->at)('06:05'));
        $this->hana->archive();
    },
    'paused' => fn () => $this->gym->suspend(User::factory()->create(['is_platform_admin' => true]), 'Unpaid'),
]);

it('clocks out who forgot to at the end of their shift, two hours after, to be checked', function () {
    ($this->shiftOf)($this->hana, '06:00', '14:00');
    $clockIn = ($this->cameAt)($this->hana, '05:50');

    $this->travelTo(($this->at)('15:59'));
    $this->artisan('shifts:close-forgotten')->expectsOutput('Closed 0 forgotten clock-ins.');
    $this->travelTo(($this->at)('16:00'));
    $this->artisan('shifts:close-forgotten')->expectsOutput('Closed 1 forgotten clock-ins.');

    expect($clockIn->refresh())->isToCheck()->toBeTrue()
        ->and($clockIn->clocked_out_at?->equalTo(($this->at)('14:00')))->toBeTrue();
});

it('waits for the last of shifts that follow one another, and not for one later that day', function () {
    ($this->shiftOf)($this->hana, '06:00', '10:00');
    ($this->shiftOf)($this->hana, '11:00', '15:00');
    ($this->shiftOf)($this->hana, '18:00', '22:00');
    $clockIn = ($this->cameAt)($this->hana, '06:05');

    $this->travelTo(($this->at)('16:59'));
    expect($clockIn->closeIfForgotten(CarbonImmutable::now()))->toBeFalse();
    $this->travelTo(($this->at)('17:00'));
    expect($clockIn->closeIfForgotten(CarbonImmutable::now()))->toBeTrue()
        ->and($clockIn->clocked_out_at?->equalTo(($this->at)('15:00')))->toBeTrue();
});

it('gives no hours for a clock-out forgotten without a shift, until a manager sets them', function () {
    $clockIn = ($this->cameAt)($this->hana, '05:00');

    $this->travelTo(($this->at)('20:59'));
    expect($clockIn->closeIfForgotten(CarbonImmutable::now()))->toBeFalse();
    $this->travelTo(($this->at)('21:00'));
    expect($clockIn->closeIfForgotten(CarbonImmutable::now()))->toBeTrue()
        ->and($clockIn->clocked_out_at?->equalTo($clockIn->clocked_in_at))->toBeTrue();
});

it('remakes someone\'s shifts when they are archived, restored, or given another role or branches', function () {
    ($this->setWeek)([2]);
    $count = fn (): int => Shift::query()->where('staff_id', $this->hana->id)->count();
    ($this->cameAt)($this->hana, '04:00');
    expect($count())->toBe(4);

    $this->hana->archive();
    expect($count())->toBe(0)
        ->and(ClockIn::query()->firstOrFail())->isToCheck()->toBeTrue()
        ->and(ClockIn::openOf($this->hana))->toBeNull();

    $this->hana->restore();
    expect($count())->toBe(4);
    $this->hana->reassign(StaffRole::Receptionist, $this->bole);
    expect($count())->toBe(0);
    $this->hana->reassign(StaffRole::Receptionist, $this->main, $this->bole);
    expect($count())->toBe(4);
    $this->hana->reassign(StaffRole::Trainer, $this->main);
    expect($count())->toBe(0);
});

it('counts nothing against anyone for a shift during a pause, and makes the rota again when it ends', function () {
    ($this->setWeek)([1]);
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $today = Shift::query()->where('staff_id', $this->hana->id)->orderBy('starts_at')->firstOrFail();
    $standing = fn (): ShiftState => ShiftStandings::on($this->gym, $today, CarbonImmutable::now())->state;
    $this->travelTo(($this->at)('06:05'));
    $this->gym->suspend($admin, 'Unpaid');
    $this->travelTo(($this->at)('09:00', '2027-01-06'));

    expect($standing())->toBe(ShiftState::NotChecked);

    $this->gym->refresh()->resume($admin);

    expect($standing())->toBe(ShiftState::NotChecked)
        ->and(Shift::query()->where('staff_id', $this->hana->id)->max('day'))->toBe('2027-02-01');
});

it('forgets why staff were off, and why their times changed, when a closed gym is erased', function () {
    ($this->setWeek)([2]);
    $now = CarbonImmutable::now();
    Shift::setDay($this->hana, CarbonImmutable::parse('2026-12-08'), [], 'Hana is unwell', $this->owner, $now);
    StaffTimeOff::add($this->hana, CarbonImmutable::parse('2026-12-20'), CarbonImmutable::parse('2026-12-21'), 'Operation', $this->owner, $now);
    ClockIn::record($this->hana, $this->main, $now->subHours(5), $now->subHour(), 'Hana was ill', $this->owner, $now);

    $this->gym->close(User::factory()->create(['is_platform_admin' => true]), 'Closing');
    $this->travelTo($now->addDays(Organization::DAYS_UNTIL_ERASED + 1));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    expect(DB::table('shifts')->whereNotNull('note')->count())->toBe(0)
        ->and(DB::table('staff_time_off')->pluck('reason')->all())->toBe([null])
        ->and(DB::table('staff_time_off')->whereNotNull('kind')->count() + DB::table('leave_days')->count())->toBe(0)
        ->and(DB::table('clock_in_changes')->pluck('reason')->all())->toBe(['']);
});
