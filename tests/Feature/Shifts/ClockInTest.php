<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Exceptions\ClockInRefused;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInChange;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSettings;
use App\Domains\Shifts\Standings\ShiftStandings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    // Monday, a quarter of an hour before Hana's shift.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 05:45', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    [$this->screen, $this->token] = ClockInScreen::setUp($this->main, 'Front desk tablet', $this->owner);

    $this->at = fn (string $time, string $day = '2026-12-07'): CarbonImmutable => CarbonImmutable::parse("{$day} {$time}", 'Africa/Addis_Ababa');
    $this->goTo = fn (string $time, string $day = '2026-12-07') => $this->travelTo(($this->at)($time, $day));
    $this->shift = Shift::factory()->create([
        'staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'day' => '2026-12-07',
        'starts_at' => ($this->at)('06:00')->utc(), 'ends_at' => ($this->at)('14:00')->utc(),
    ]);
    $this->clockIn = fn (string $time) => tap(($this->goTo)($time), fn () => ClockIn::in($this->hana, $this->main, $this->screen->code(CarbonImmutable::now()), CarbonImmutable::now()));
    $this->clockOut = fn (string $time) => tap(($this->goTo)($time), fn () => ClockIn::out($this->hana, $this->screen->code(CarbonImmutable::now()), CarbonImmutable::now()));
    $this->standing = fn (?Shift $shift = null) => ShiftStandings::on($this->gym, ($shift ?? $this->shift)->refresh(), CarbonImmutable::now());
    // A code no screen shows now.
    $this->wrongCode = fn (): string => collect(['0000', '1111', '2222'])->first(fn (string $code): bool => ! ClockInScreen::anyShows($this->main, $code, CarbonImmutable::now()));
});

it('shows a code that changes every minute, works a minute longer, and only at its own branch', function () {
    [$atBole] = ClockInScreen::setUp($this->bole, 'Bole tablet', $this->owner);
    // Known secrets, so two codes never happen to be the same.
    $this->screen->forceFill(['secret' => base64_encode(str_repeat('a', 32))])->save();
    $atBole->forceFill(['secret' => base64_encode(str_repeat('b', 32))])->save();
    $now = CarbonImmutable::now();
    $code = $this->screen->code($now);

    expect($code)->toMatch('/^\d{4}$/')
        ->and($this->screen->code($now->addSeconds(59)))->toBe($code)
        ->and($this->screen->secondsLeft($now->addSeconds(20)))->toBe(40)
        ->and($this->screen->code($now->addMinute()))->not->toBe($code)
        ->and(ClockInScreen::anyShows($this->main, $code, $now->addSeconds(119)))->toBeTrue()
        ->and(ClockInScreen::anyShows($this->main, $code, $now->addMinutes(2)))->toBeFalse()
        ->and(ClockInScreen::anyShows($this->main, $atBole->code($now), $now))->toBeFalse();
});

it('is known by the token its browser holds, until it is removed, and keeps both secrets hidden', function () {
    $code = $this->screen->code(CarbonImmutable::now());

    expect(ClockInScreen::holding($this->token)?->id)->toBe($this->screen->id)
        ->and(ClockInScreen::holding('another'))->toBeNull()
        ->and(DB::table('clock_in_screens')->value('token_hash'))->not->toBe($this->token)
        ->and(DB::table('clock_in_screens')->value('secret'))->not->toBe($this->screen->getAttribute('secret'))
        ->and($this->screen->toArray())->not->toHaveKeys(['secret', 'token_hash']);

    $this->screen->remove(CarbonImmutable::now());

    expect(ClockInScreen::holding($this->token))->toBeNull()
        ->and(ClockInScreen::anyShows($this->main, $code, CarbonImmutable::now()))->toBeFalse();
});

it('clocks someone in and out with the code, as often as they come and go', function () {
    ($this->clockIn)('05:50');

    expect(ClockIn::openOf($this->hana)?->branch_id)->toBe($this->main->id)
        ->and(fn () => ($this->clockIn)('05:51'))->toThrow(ClockInRefused::class, 'You are clocked in already. Clock out first.');

    ($this->clockOut)('10:00');

    expect(fn () => ($this->clockOut)('10:01'))->toThrow(ClockInRefused::class, 'You aren\'t clocked in.');

    ($this->clockIn)('10:30');
    ($this->clockOut)('14:00');

    expect(ClockIn::query()->orderBy('clocked_in_at')->get()->map(fn (ClockIn $clockIn): string => $clockIn->clocked_in_at->format('H:i').'-'.$clockIn->clocked_out_at?->format('H:i'))->all())
        ->toBe(['02:50-07:00', '07:30-11:00']);
});

it('makes someone wait after five wrong codes, even with the right one, and nobody else', function () {
    foreach (range(1, 5) as $try) {
        expect(fn () => ClockIn::in($this->hana, $this->main, ($this->wrongCode)(), CarbonImmutable::now()))
            ->toThrow(ClockInRefused::class, 'That isn\'t the code on the screen at Main now. It changes every minute.');
    }

    expect(fn () => ($this->clockIn)('05:46'))->toThrow(ClockInRefused::class, 'Too many wrong codes. Try again in 9 minutes.');

    ClockIn::in($this->owner, $this->main, $this->screen->code(CarbonImmutable::now()), CarbonImmutable::now());
    ($this->clockIn)('05:56');

    expect(ClockIn::openOf($this->owner))->not->toBeNull()
        ->and(ClockIn::openOf($this->hana))->not->toBeNull();
});

it('refuses to clock in where no screen shows a code, or at a branch they don\'t work at', function () {
    expect(fn () => ClockIn::in($this->hana, $this->bole, '1234', CarbonImmutable::now()))
        ->toThrow(ClockInRefused::class, 'No screen shows the clock-in code at Bole. Ask a manager to record your time.');

    $this->hana->assignToBranches($this->bole);

    expect(fn () => ClockIn::in($this->hana->refresh(), $this->main, $this->screen->code(CarbonImmutable::now()), CarbonImmutable::now()))
        ->toThrow(ClockInRefused::class, 'Choose a branch this person works at.');
});

it('says where a shift stands as the day goes', function () {
    expect(($this->standing)()->state)->toBe(ShiftState::ToCome);
    ($this->goTo)('06:10');
    expect(($this->standing)()->state)->toBe(ShiftState::ToCome);
    ($this->goTo)('06:11');
    expect(($this->standing)())->state->toBe(ShiftState::Late)->minutesLate->toBe(11);

    ($this->clockIn)('06:20');
    expect(($this->standing)())->state->toBe(ShiftState::In)->minutesLate->toBe(20)->isOnTime()->toBeFalse();
    ($this->clockOut)('12:00');
    expect(($this->standing)())->state->toBe(ShiftState::Out)->minutesEarly->toBe(0);
    ($this->goTo)('14:00');
    expect(($this->standing)())->state->toBe(ShiftState::Worked)->minutesLate->toBe(20)->minutesEarly->toBe(120);
});

it('calls nobody late or early within the gym\'s minutes', function (int $minutes, string $in, string $out, int $late, int $early) {
    ShiftSettings::of($this->gym)->set($minutes);
    ($this->clockIn)($in);
    ($this->clockOut)($out);
    ($this->goTo)('15:00');

    expect(($this->standing)())->state->toBe(ShiftState::Worked)->minutesLate->toBe($late)->minutesEarly->toBe($early)
        ->and(($this->standing)()->isOnTime())->toBe($late === 0 && $early === 0);
})->with([
    'the ten a gym starts with' => [10, '06:10', '13:50', 0, 0],
    'a minute more' => [10, '06:11', '13:49', 11, 11],
    'none let pass' => [0, '06:01', '13:59', 1, 1],
    'early in and late out' => [0, '05:46', '14:30', 0, 0],
]);

it('says who missed a shift, only when a screen at the branch showed a code as it started', function () {
    $atBole = Shift::factory()->create([
        'staff_id' => $this->owner->id, 'branch_id' => $this->bole->id, 'day' => '2026-12-07',
        'starts_at' => ($this->at)('06:00')->utc(), 'ends_at' => ($this->at)('14:00')->utc(),
    ]);
    ($this->goTo)('07:00');
    ClockInScreen::setUp($this->bole, 'Bole tablet', $this->owner);

    expect(($this->standing)($atBole)->state)->toBe(ShiftState::NotChecked);

    ($this->goTo)('14:00');
    $this->screen->remove(CarbonImmutable::now());

    expect(($this->standing)()->state)->toBe(ShiftState::Missed)
        ->and(($this->standing)($atBole)->state)->toBe(ShiftState::NotChecked);

    $this->shift->takeOff('Swapped with Selam', $this->owner, CarbonImmutable::now());

    expect(($this->standing)()->state)->toBe(ShiftState::Off);
});

it('counts being in for the shift it is for, not another that day or one at another branch', function () {
    $evening = Shift::factory()->create([
        'staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'day' => '2026-12-07',
        'starts_at' => ($this->at)('14:00')->utc(), 'ends_at' => ($this->at)('18:00')->utc(),
    ]);
    $elsewhere = Shift::factory()->create([
        'staff_id' => $this->hana->id, 'branch_id' => $this->bole->id, 'day' => '2026-12-07',
        'starts_at' => ($this->at)('19:00')->utc(), 'ends_at' => ($this->at)('20:00')->utc(),
    ]);

    // In just before the first, so it is for that one alone.
    ($this->clockIn)('05:50');
    expect(($this->standing)()->state)->toBe(ShiftState::In)
        ->and(($this->standing)($evening)->state)->toBe(ShiftState::ToCome);

    // Straight on into the next, without clocking out between.
    ($this->goTo)('14:30');
    expect(($this->standing)()->state)->toBe(ShiftState::Worked)
        ->and(($this->standing)($evening))->state->toBe(ShiftState::In)->minutesLate->toBe(0);

    ($this->clockOut)('19:30');
    expect(($this->standing)($elsewhere)->state)->toBe(ShiftState::NotChecked);
});

it('works out a whole list with the same few queries', function () {
    Shift::factory()->count(5)->sequence(fn ($sequence): array => [
        'starts_at' => ($this->at)('06:00')->addDays($sequence->index + 1)->utc(),
        'ends_at' => ($this->at)('14:00')->addDays($sequence->index + 1)->utc(),
        'day' => ($this->at)('06:00')->addDays($sequence->index + 1)->toDateString(),
    ])->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id]);
    $shifts = Shift::query()->get();
    DB::enableQueryLog();

    expect(ShiftStandings::of($this->gym, $shifts, CarbonImmutable::now()))->toHaveCount(6)
        ->and(DB::getQueryLog())->toHaveCount(3);
});

it('records, corrects and removes a time for someone, keeping what it was, by whom and why', function () {
    ($this->goTo)('15:00');
    $clockIn = ClockIn::record($this->hana, $this->main, ($this->at)('06:00'), null, 'Forgot their phone', $this->owner, CarbonImmutable::now());

    expect($clockIn)->recorded_by_staff_id->toBe($this->owner->id)->clocked_out_at->toBeNull();

    $clockIn->correct(($this->at)('06:30'), ($this->at)('14:00'), 'Came later', $this->owner, CarbonImmutable::now());
    expect(($this->standing)())->minutesLate->toBe(30)->state->toBe(ShiftState::Worked);

    $clockIn->remove('It was Selam', $this->owner, CarbonImmutable::now());
    expect(($this->standing)()->state)->toBe(ShiftState::Missed)
        ->and(fn () => $clockIn->remove('Again', $this->owner, CarbonImmutable::now()))->toThrow(ClockInRefused::class, 'This clock-in was removed.');

    $time = fn (?CarbonImmutable $moment): ?string => $moment?->setTimezone($this->gym->timezone)->format('H:i');

    expect($clockIn->changes()->orderBy('id')->get()->map(fn (ClockInChange $change): array => [
        $change->reason, $time($change->was_in_at), $time($change->was_out_at), $time($change->in_at), $time($change->out_at),
    ])->all())->toBe([
        ['Forgot their phone', null, null, '06:00', null],
        ['Came later', '06:00', null, '06:30', '14:00'],
        ['It was Selam', '06:30', '14:00', null, null],
    ])->and($clockIn->changes()->value('changed_by_staff_id'))->toBe($this->owner->id);
});

it('no longer needs checking once a forgotten clock-out is corrected', function () {
    ($this->clockIn)('06:00');
    ($this->goTo)('16:00');
    $clockIn = ClockIn::openOf($this->hana);
    $clockIn?->closeForThem($this->shift->ends_at, CarbonImmutable::now());

    expect($clockIn?->isToCheck())->toBeTrue();

    $clockIn?->correct(($this->at)('06:00'), ($this->at)('13:00'), 'Selam saw them go', $this->owner, CarbonImmutable::now());

    expect($clockIn?->isToCheck())->toBeFalse()
        ->and(($this->standing)()->minutesEarly)->toBe(60);
});

it('refuses times that can\'t be', function (string $in, ?string $out, string $message, string $field) {
    ($this->goTo)('15:00');
    ClockIn::factory()->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'clocked_in_at' => ($this->at)('06:00')->utc(), 'clocked_out_at' => ($this->at)('10:00')->utc()]);
    $moment = fn (?string $time): ?CarbonImmutable => $time === null ? null : CarbonImmutable::parse($time, $this->gym->timezone);

    try {
        ClockIn::record($this->hana, $this->main, $moment($in), $moment($out), 'Forgot', $this->owner, CarbonImmutable::now());
    } catch (ClockInRefused $refusal) {
        expect($refusal)->getMessage()->toBe($message)->field->toBe($field);

        return;
    }

    $this->fail('It was recorded.');
})->with([
    'in later than now' => ['2026-12-07 15:01', null, 'This time hasn\'t come yet.', 'clocked_in_at'],
    'out later than now' => ['2026-12-07 14:00', '2026-12-07 15:01', 'This time hasn\'t come yet.', 'clocked_out_at'],
    'out before in' => ['2026-12-07 14:00', '2026-12-07 13:00', 'They can\'t have gone before they came.', 'clocked_out_at'],
    'more than a day' => ['2026-12-05 14:00', '2026-12-06 14:01', 'That is more than 24 hours. Enter when they went.', 'clocked_out_at'],
    'too long ago' => ['2026-10-05 14:00', '2026-10-05 15:00', 'Times can be recorded or corrected up to 62 days back.', 'clocked_in_at'],
    'over another' => ['2026-12-07 09:00', '2026-12-07 11:00', 'This person is already clocked in for part of that time.', 'clocked_in_at'],
    'still here, but another came since' => ['2026-12-07 05:00', null, 'This person is already clocked in for part of that time.', 'clocked_in_at'],
]);

it('never holds one person in twice at once, whatever the code does', function () {
    $times = ['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'clocked_out_at' => null];
    ClockIn::factory()->create([...$times, 'clocked_in_at' => ($this->at)('05:00')->utc()]);

    expect(fn () => ClockIn::factory()->create([...$times, 'clocked_in_at' => ($this->at)('05:30')->utc()]))->toThrow(QueryException::class, 'clock_ins_one_at_a_time');
});
