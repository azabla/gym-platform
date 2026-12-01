<?php

declare(strict_types=1);

use App\Domains\Classes\Events\GroupClassCancelled;
use App\Domains\Classes\Events\GroupClassChanged;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    // Tuesday 1 December 2026, 10:00 where the gym is.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->now = CarbonImmutable::now();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->localTimes = fn (): array => GroupClass::query()->orderBy('starts_at')->get()
        ->map(fn (GroupClass $groupClass): string => $groupClass->starts_at->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->all();
});

it('makes a weekly class two weeks ahead, never on a day the branch is closed or at a time past, once', function () {
    BranchClosure::schedule($this->owner, [$this->main], CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-08'), 'Repairs');

    $tuesdays = ClassSchedule::start($this->boxing, $this->main, $this->trainer, 2, '18:00', 60, 20, 'Studio 1', CarbonImmutable::parse('2026-12-01'), null, $this->owner, $this->now);
    ClassSchedule::start($this->boxing, $this->main, null, 2, '07:00', 60, 20, null, CarbonImmutable::parse('2026-12-01'), null, $this->owner, $this->now);

    expect(($this->localTimes)())->toBe(['2026-12-01 18:00'])
        ->and($tuesdays->classes()->sole()->room)->toBe('Studio 1')
        ->and($tuesdays->classes()->sole()->trainer_staff_id)->toBe($this->trainer->id);

    $this->travelTo(CarbonImmutable::parse('2026-12-03 00:30', 'Africa/Addis_Ababa'));
    $this->artisan('classes:make-ahead')->assertSuccessful();
    $this->artisan('classes:make-ahead')->assertSuccessful();

    expect(($this->localTimes)())->toBe(['2026-12-01 18:00', '2026-12-15 07:00', '2026-12-15 18:00']);
});

it('keeps to the slot\'s first and last days', function () {
    ClassSchedule::start($this->boxing, $this->main, null, 3, '18:00', 60, 20, null, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-10'), $this->owner, $this->now);

    expect(($this->localTimes)())->toBe(['2026-12-09 18:00']);

    expect(fn () => ClassSchedule::start($this->boxing, $this->main, null, 3, '18:00', 60, 20, null, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-03'), $this->owner, $this->now))
        ->toThrow(ClassRefused::class, 'The last day can\'t be before the first.');
});

it('refuses an archived class, a staff member who isn\'t a trainer, a length not offered, and too many places', function () {
    $archived = ClassType::factory()->for($this->gym)->create();
    $archived->delete();
    $desk = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);

    expect(GroupClass::refusalToRun($archived, $this->main, null, 60, 20)?->field)->toBe('class_type_id')
        ->and(GroupClass::refusalToRun($this->boxing, $this->main, $desk, 60, 20)?->field)->toBe('trainer_staff_id')
        ->and(GroupClass::refusalToRun($this->boxing, $this->main, null, 50, 20)?->field)->toBe('minutes')
        ->and(GroupClass::refusalToRun($this->boxing, $this->main, null, 60, 201)?->field)->toBe('capacity')
        ->and(GroupClass::refusalToRun($this->boxing, $this->main, $this->trainer, 60, 20))->toBeNull();
});

it('adds a one-off class, changes it, telling its members when it moves, and cancels it', function () {
    Event::fake([GroupClassChanged::class, GroupClassCancelled::class]);

    $groupClass = GroupClass::addOneOff($this->boxing, $this->main, null, CarbonImmutable::parse('2026-12-05 09:00', 'Africa/Addis_Ababa'), 60, 15, null, $this->now);

    $groupClass->change(null, CarbonImmutable::parse('2026-12-05 09:00', 'Africa/Addis_Ababa'), 60, 25, 'Studio 2', $this->now);
    Event::assertNotDispatched(GroupClassChanged::class);

    $groupClass->change($this->trainer, CarbonImmutable::parse('2026-12-05 10:00', 'Africa/Addis_Ababa'), 60, 25, 'Studio 2', $this->now);
    Event::assertDispatched(GroupClassChanged::class);

    $groupClass->cancel($this->owner, 'Trainer ill', $this->now);
    Event::assertDispatched(GroupClassCancelled::class);

    expect($groupClass->refresh()->capacity)->toBe(25)
        ->and($groupClass->cancel_reason)->toBe('Trainer ill');

    expect(fn () => $groupClass->cancel($this->owner, 'Again', $this->now))->toThrow(ClassRefused::class, 'This class is cancelled.')
        ->and(fn () => GroupClass::addOneOff($this->boxing, $this->main, null, CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'), 60, 15, null, $this->now))->toThrow(ClassRefused::class, 'Choose a time that hasn\'t passed.');
});

it('takes a slot off the timetable, cancelling its classes still to come', function () {
    $schedule = ClassSchedule::start($this->boxing, $this->main, null, 2, '18:00', 60, 20, null, CarbonImmutable::parse('2026-12-01'), null, $this->owner, $this->now);
    $schedule->stop($this->owner, $this->now);

    expect($schedule->classes()->count())->toBe(2)
        ->and($schedule->classes()->whereNull('cancelled_at')->count())->toBe(0)
        ->and($schedule->makeClassesAhead($this->now))->toBe(0);

    expect(fn () => $schedule->stop($this->owner, $this->now))->toThrow(ClassRefused::class);
});
