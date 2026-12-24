<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Shifts\Rota;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // Monday noon.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date);
    $this->window = fn (int $weekday, string $from, string $until, ?Branch $branch = null): array => ['weekday' => $weekday, 'branch_id' => ($branch ?? $this->main)->id, 'starts_at' => $from, 'ends_at' => $until];
    $this->setWeek = fn (array ...$windows) => StaffHour::setFor($this->hana, $windows, $this->owner, CarbonImmutable::now());
    // The shifts they are expected on, such as "Main 14 Dec 06:00-14:00".
    $this->rotaOf = fn (Staff $staff): array => Shift::query()->with('branch')->where('staff_id', $staff->id)->onTheRota()->orderBy('starts_at')->get()
        ->map(fn (Shift $shift): string => $shift->branch?->name.' '.$shift->starts_at->setTimezone($this->gym->timezone)->format('j M H:i').'-'.$shift->ends_at->setTimezone($this->gym->timezone)->format('H:i'))
        ->all();
    $this->shiftOn = fn (string $date): Shift => Shift::query()->where('staff_id', $this->hana->id)->onDays(($this->day)($date), ($this->day)($date))->orderBy('starts_at')->firstOrFail();
});

it('makes shifts four weeks ahead from the week, from now on, some running into the next morning', function () {
    ($this->setWeek)(($this->window)(1, '06:00', '14:00'), ($this->window)(2, '22:00', '06:00', $this->bole));

    expect(($this->rotaOf)($this->hana))->toBe([
        'Bole 8 Dec 22:00-06:00', 'Main 14 Dec 06:00-14:00',
        'Bole 15 Dec 22:00-06:00', 'Main 21 Dec 06:00-14:00',
        'Bole 22 Dec 22:00-06:00', 'Main 28 Dec 06:00-14:00',
        'Bole 29 Dec 22:00-06:00',
    ])->and(($this->shiftOn)('2026-12-08')->ends_at->toIso8601String())->toBe('2026-12-09T03:00:00+00:00');
});

it('changes the shifts to come when the week changes, except days changed by hand and shifts that have started', function () {
    ($this->setWeek)(($this->window)(1, '14:00', '18:00'), ($this->window)(3, '06:00', '14:00'));
    $kept = ($this->shiftOn)('2026-12-23')->id;
    ($this->shiftOn)('2026-12-09')->change($this->bole, '08:00', '12:00', 'Covering for Selam', $this->owner, CarbonImmutable::now());
    ($this->shiftOn)('2026-12-16')->takeOff(null, $this->owner, CarbonImmutable::now());
    $this->travelTo(CarbonImmutable::parse('2026-12-07 15:00', $this->gym->timezone));

    ($this->setWeek)(($this->window)(3, '06:00', '14:00'), ($this->window)(5, '06:00', '14:00'));

    expect(($this->rotaOf)($this->hana))->toBe([
        'Main 7 Dec 14:00-18:00', 'Bole 9 Dec 08:00-12:00', 'Main 11 Dec 06:00-14:00', 'Main 18 Dec 06:00-14:00',
        'Main 23 Dec 06:00-14:00', 'Main 25 Dec 06:00-14:00', 'Main 30 Dec 06:00-14:00', 'Main 1 Jan 06:00-14:00',
    ])->and(($this->shiftOn)('2026-12-23')->id)->toBe($kept);
});

it('refuses a week that can\'t be worked', function (Closure $week, string $message) {
    expect(fn () => StaffHour::setFor(...[...$week->call($this), $this->owner, CarbonImmutable::now()]))->toThrow(ShiftRefused::class, $message);
})->with([
    'no time at all' => [fn () => [$this->hana, [($this->window)(1, '06:00', '06:00')]], 'A shift can\'t end at the time it starts.'],
    'two at once' => [fn () => [$this->hana, [($this->window)(1, '06:00', '14:00'), ($this->window)(1, '13:00', '18:00', $this->bole)]], 'Two of these hours overlap.'],
    'a night running into the next morning\'s' => [fn () => [$this->hana, [($this->window)(1, '22:00', '06:00'), ($this->window)(2, '05:00', '12:00')]], 'Two of these hours overlap.'],
    'Sunday night running into Monday' => [fn () => [$this->hana, [($this->window)(1, '05:00', '12:00'), ($this->window)(7, '22:00', '06:00')]], 'Two of these hours overlap.'],
    'a branch they don\'t work at' => [function () {
        $this->hana->assignToBranches($this->main);

        return [$this->hana->refresh(), [($this->window)(1, '06:00', '14:00', $this->bole)]];
    }, 'Choose a branch this person works at.'],
    'a trainer' => [fn () => [$this->trainer, [($this->window)(1, '06:00', '14:00')]], 'A trainer\'s shifts follow their Trainer hours and time off. Change them there.'],
    'someone archived' => [function () {
        $this->hana->delete();

        return [$this->hana, []];
    }, 'This staff member is archived.'],
]);

it('takes their shifts away on days off, and gives them back when the time off is removed', function () {
    ($this->setWeek)(($this->window)(1, '14:00', '18:00'), ($this->window)(2, '06:00', '14:00'), ($this->window)(3, '06:00', '14:00'));
    $all = ($this->rotaOf)($this->hana);
    ($this->shiftOn)('2026-12-09')->change($this->main, '10:00', '14:00', null, $this->owner, CarbonImmutable::now());
    // They rang in sick, and it is recorded the next day.
    $this->travelTo(CarbonImmutable::parse('2026-12-08 05:00', $this->gym->timezone));

    $timeOff = StaffTimeOff::add($this->hana, ($this->day)('2026-12-07'), ($this->day)('2026-12-09'), ' Sick ', $this->owner, CarbonImmutable::now());

    expect($timeOff->reason)->toBe('Sick')
        ->and(($this->rotaOf)($this->hana)[0])->toBe('Main 14 Dec 14:00-18:00')
        ->and(($this->shiftOn)('2026-12-07')->staff_time_off_id)->toBe($timeOff->id);

    $timeOff->remove($this->owner, CarbonImmutable::now());

    expect(array_slice(($this->rotaOf)($this->hana), 0, count($all)))->toBe($all)
        ->and(StaffTimeOff::query()->count())->toBe(0);
});

it('makes no shifts on days off given before the days come', function () {
    ($this->setWeek)(($this->window)(1, '06:00', '14:00'));
    StaffTimeOff::add($this->hana, ($this->day)('2027-01-02'), ($this->day)('2027-01-05'), null, $this->owner, CarbonImmutable::now());

    $this->travelTo(CarbonImmutable::parse('2026-12-20 00:40', $this->gym->timezone));
    $this->artisan('shifts:make-ahead')->assertSuccessful();

    expect(($this->rotaOf)($this->hana))->toBe(['Main 14 Dec 06:00-14:00', 'Main 21 Dec 06:00-14:00', 'Main 28 Dec 06:00-14:00', 'Main 11 Jan 06:00-14:00']);
});

it('refuses time off out of order or too long ago', function (string $from, string $until, string $message) {
    expect(fn () => StaffTimeOff::add($this->hana, ($this->day)($from), ($this->day)($until), null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $message);
})->with([
    ['2026-12-09', '2026-12-08', 'The last day can\'t be before the first.'],
    ['2026-11-05', '2026-12-08', 'Time off can be recorded up to 31 days back.'],
]);

it('adds an extra shift beside the day\'s others, and undoes what was changed that day', function () {
    ($this->setWeek)(($this->window)(2, '06:00', '14:00'));
    $extra = Shift::add($this->hana, $this->bole, ($this->day)('2026-12-08'), '16:00', '20:00', 'Stock count', $this->owner, CarbonImmutable::now());

    expect(array_slice(($this->rotaOf)($this->hana), 0, 2))->toBe(['Main 8 Dec 06:00-14:00', 'Bole 8 Dec 16:00-20:00'])
        ->and($extra->note)->toBe('Stock count')
        ->and($extra->changed_by_staff_id)->toBe($this->owner->id);

    ($this->shiftOn)('2026-12-08')->takeOff('Swapped with Selam', $this->owner, CarbonImmutable::now());
    expect(($this->rotaOf)($this->hana)[0])->toBe('Bole 8 Dec 16:00-20:00');

    $extra->undoChange($this->owner, CarbonImmutable::now());
    expect(array_slice(($this->rotaOf)($this->hana), 0, 2))->toBe(['Main 8 Dec 06:00-14:00', 'Main 15 Dec 06:00-14:00']);
});

it('takes a missed shift off the rota, and puts it back', function () {
    ($this->setWeek)(($this->window)(1, '14:00', '18:00'));
    $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', $this->gym->timezone));
    $missed = ($this->shiftOn)('2026-12-07');

    expect(fn () => $missed->change($this->main, '15:00', '18:00', null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, 'This shift has started, so its hours can\'t change.');

    $missed->takeOff('The branch had no power', $this->owner, CarbonImmutable::now());
    expect(($this->rotaOf)($this->hana)[0])->toBe('Main 14 Dec 14:00-18:00')
        ->and(fn () => $missed->takeOff(null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, 'This shift is already off the rota.');

    $missed->undoChange($this->owner, CarbonImmutable::now());
    expect(($this->rotaOf)($this->hana)[0])->toBe('Main 7 Dec 14:00-18:00')
        ->and(fn () => $missed->undoChange($this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, 'This day follows the week already.');
});

it('refuses an extra shift that can\'t be worked', function (string $day, string $from, string $until, string $message, ?Closure $before = null) {
    ($this->setWeek)(($this->window)(2, '06:00', '14:00'));
    $before?->call($this);

    expect(fn () => Shift::add($this->hana->refresh(), $this->bole, ($this->day)($day), $from, $until, null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $message);
})->with([
    'over another shift' => ['2026-12-08', '13:00', '18:00', 'This person already has a shift at that time.'],
    'in the past' => ['2026-12-07', '11:00', '18:00', 'A shift can start now at the earliest.'],
    'too far ahead' => ['2027-01-04', '06:00', '14:00', 'Days can be changed up to 4 weeks ahead. Use time off for days further on.'],
    'no time at all' => ['2026-12-09', '06:00', '06:00', 'A shift can\'t end at the time it starts.'],
    'on a day off' => ['2026-12-09', '06:00', '14:00', 'This person has time off that day. Remove it first.', function () {
        StaffTimeOff::add($this->hana, ($this->day)('2026-12-09'), ($this->day)('2026-12-09'), null, $this->owner, CarbonImmutable::now());
    }],
    'at a branch they don\'t work at' => ['2026-12-09', '06:00', '14:00', 'Choose a branch this person works at.', function () {
        $this->hana->assignToBranches($this->main);
    }],
]);

it('has no shifts on days the branch is closed all day, and has them again when the closure is taken back', function (?string $opensAt, bool $works) {
    ($this->setWeek)(($this->window)(2, '06:00', '14:00'), ($this->window)(3, '06:00', '14:00', $this->bole));
    $all = ($this->rotaOf)($this->hana);

    $closures = BranchClosure::schedule($this->owner, [$this->main], ($this->day)('2026-12-08'), ($this->day)('2026-12-09'), 'Repairs', $opensAt, $opensAt === null ? null : '20:00');

    expect(($this->rotaOf)($this->hana))->toBe($works ? $all : array_slice($all, 1));

    // Its members were never told, and staff get their shifts back all the same.
    $closures->sole()->forceFill(['members_told_at' => null])->save();
    $closures->sole()->takeBack();

    expect(($this->rotaOf)($this->hana))->toBe($all);
})->with(['closed all day' => [null, false], 'open other hours' => ['08:00', true]]);

it('makes trainers\' shifts from their Trainer hours and time off, changed only there', function () {
    TrainerHour::setFor($this->trainer, [($this->window)(2, '07:00', '10:00'), ($this->window)(3, '07:00', '10:00', $this->bole)]);
    expect(array_slice(($this->rotaOf)($this->trainer), 0, 3))->toBe(['Main 8 Dec 07:00-10:00', 'Bole 9 Dec 07:00-10:00', 'Main 15 Dec 07:00-10:00']);

    $timeOff = TrainerTimeOff::add($this->trainer, ($this->day)('2026-12-08'), ($this->day)('2026-12-08'), null, $this->trainer, CarbonImmutable::now());
    expect(($this->rotaOf)($this->trainer)[0])->toBe('Bole 9 Dec 07:00-10:00');

    $timeOff->remove();
    $shift = Shift::query()->where('staff_id', $this->trainer->id)->orderBy('starts_at')->firstOrFail();
    $onlyThere = 'A trainer\'s shifts follow their Trainer hours and time off. Change them there.';

    expect(($this->rotaOf)($this->trainer)[0])->toBe('Main 8 Dec 07:00-10:00')
        ->and(fn () => Shift::add($this->trainer, $this->main, ($this->day)('2026-12-10'), '07:00', '10:00', null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $onlyThere)
        ->and(fn () => $shift->change($this->main, '08:00', '10:00', null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $onlyThere)
        ->and(fn () => $shift->takeOff(null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $onlyThere)
        ->and(fn () => StaffTimeOff::add($this->trainer, ($this->day)('2026-12-10'), ($this->day)('2026-12-10'), null, $this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class, $onlyThere);

    // One they missed can still be let go.
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00', $this->gym->timezone));
    $shift->takeOff('Sick', $this->owner, CarbonImmutable::now());
    expect(($this->rotaOf)($this->trainer)[0])->toBe('Bole 9 Dec 07:00-10:00');
});

it('makes the next day\'s shifts every night, once, and none at a paused gym', function () {
    ($this->setWeek)(($this->window)(1, '06:00', '14:00'));
    $this->travelTo(CarbonImmutable::parse('2026-12-08 00:40', $this->gym->timezone));

    $this->artisan('shifts:make-ahead')->expectsOutput('Made 1 shifts.')->assertSuccessful();
    $this->artisan('shifts:make-ahead')->expectsOutput('Made 0 shifts.')->assertSuccessful();
    expect(($this->rotaOf)($this->hana))->toHaveCount(4);

    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 00:40', $this->gym->timezone));
    $this->artisan('shifts:make-ahead')->expectsOutput('Made 0 shifts.')->assertSuccessful();
});

it('never has someone in two places at once, or a shift for another gym\'s staff', function (Closure $attributes, string $violated) {
    Shift::factory()->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id]);

    expect(fn () => Shift::factory()->create($attributes->call($this)))->toThrow(QueryException::class, $violated);
})->with([
    'overlapping' => [fn () => ['staff_id' => $this->hana->id, 'branch_id' => $this->bole->id, 'starts_at' => CarbonImmutable::tomorrow()->setTime(12, 0)], 'shifts_one_at_a_time'],
    'another gym\'s staff' => [function () {
        $other = Organization::factory()->create();
        $theirs = app(CurrentOrganization::class)->run($other, fn (): Staff => Staff::factory()->for($other)->create());

        return ['staff_id' => $theirs->id, 'organization_id' => $this->gym->id, 'branch_id' => $this->bole->id];
    }, 'shifts_organization_id_staff_id_foreign'],
]);

it('keeps the shifts as they are when nothing changed', function () {
    ($this->setWeek)(($this->window)(1, '06:00', '14:00'), ($this->window)(2, '22:00', '06:00'));
    $before = Shift::query()->orderBy('id')->pluck('id')->all();

    expect(Rota::make($this->hana, CarbonImmutable::now()))->toBe(0)
        ->and(Shift::query()->orderBy('id')->pluck('id')->all())->toBe($before);
});
