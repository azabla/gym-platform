<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Trainers\BusyTime;
use App\Domains\Organizations\Trainers\TrainerCalendar;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026, 06:00 where the gym is.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00', 'Africa/Addis_Ababa'));
    $this->now = CarbonImmutable::now();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create();
    $this->pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->trainedBy($this->trainer)->create([
        'branch_id' => $this->main->id, 'starts_on' => '2026-12-01', 'ends_on' => '2027-01-31',
    ]);
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc();
});

it('refuses a session over a class the trainer teaches, and leaves the class out of the free times', function () {
    $groupClass = GroupClass::factory()->for($this->boxing, 'classType')->create([
        'branch_id' => $this->main->id, 'trainer_staff_id' => $this->trainer->id, 'starts_at' => ($this->at)('2026-12-01 09:00'), 'minutes' => 60,
    ]);

    expect($this->pack->refusalToBook(($this->at)('2026-12-01 08:30'), 60, false, $this->now)?->getMessage())->toBe('The trainer is teaching a class then.')
        ->and($this->pack->refusalToBook(($this->at)('2026-12-01 10:00'), 60, false, $this->now))->toBeNull();

    $free = collect($this->pack->freeTimes(CarbonImmutable::parse('2026-12-01'), 60, $this->now))
        ->map(fn (CarbonImmutable $moment): string => $moment->setTimezone('Africa/Addis_Ababa')->format('H:i'));

    expect($free)->not->toContain('08:30')->not->toContain('09:00')->not->toContain('09:30')->toContain('08:00')->toContain('10:00');

    $groupClass->cancel($this->owner, 'Power cut', $this->now);

    expect($this->pack->refusalToBook(($this->at)('2026-12-01 09:00'), 60, false, $this->now))->toBeNull();
});

it('keeps the weekly timetable\'s times free beyond the two weeks already made', function () {
    // Wednesdays at 18:00; classes are made until 14 December.
    ClassSchedule::start($this->boxing, $this->main, $this->trainer, 3, '18:00', 60, 12, null, $this->now, null, $this->owner, $this->now);

    expect($this->pack->refusalToBook(($this->at)('2026-12-02 18:00'), 60, false, $this->now)?->getMessage())->toBe('The trainer is teaching a class then.')
        ->and($this->pack->refusalToBook(($this->at)('2026-12-23 18:30'), 60, false, $this->now)?->getMessage())->toBe('The trainer is teaching a class then.')
        ->and($this->pack->refusalToBook(($this->at)('2026-12-24 18:00'), 60, false, $this->now))->toBeNull();

    $busy = app(TrainerCalendar::class)->busyBetween($this->trainer->id, ($this->at)('2026-12-01 00:00'), ($this->at)('2026-12-31 00:00'));

    expect(collect($busy)->map(fn (BusyTime $time): string => $time->kind.' '.$time->startsAt->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->all())->toBe([
        'class 2026-12-02 18:00',
        'class 2026-12-09 18:00',
        'slot 2026-12-16 18:00',
        'slot 2026-12-23 18:00',
        'slot 2026-12-30 18:00',
    ]);
});

it('stops counting a timetable day once its class is made, even if moved to another trainer', function () {
    $schedule = ClassSchedule::start($this->boxing, $this->main, $this->trainer, 3, '18:00', 60, 12, null, $this->now, null, $this->owner, $this->now);
    $other = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $other->assignToBranches($this->main);
    $schedule->classes()->orderBy('starts_at')->firstOrFail()->forceFill(['trainer_staff_id' => $other->id])->save();

    expect($this->pack->refusalToBook(($this->at)('2026-12-02 18:00'), 60, false, $this->now))->toBeNull();
});

it('gathers the trainer\'s days off from their time off', function () {
    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-12'), null, $this->owner, $this->now);

    $calendar = app(TrainerCalendar::class);

    expect($calendar->daysOffBetween($this->trainer->id, CarbonImmutable::parse('2026-12-11'), CarbonImmutable::parse('2026-12-20')))->toBe(['2026-12-11', '2026-12-12'])
        ->and($calendar->isOff($this->trainer->id, CarbonImmutable::parse('2026-12-10')))->toBeTrue()
        ->and($calendar->isOff($this->trainer->id, CarbonImmutable::parse('2026-12-13')))->toBeFalse();
});
