<?php

declare(strict_types=1);

use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Notifications\ClassesNeedATrainer;
use App\Notifications\MessageText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026, 06:00 where the gym is.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00', 'Africa/Addis_Ababa'));
    $this->now = CarbonImmutable::now();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc();
    $this->pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->trainedBy($this->trainer)->create([
        'branch_id' => $this->main->id, 'starts_on' => '2026-12-01', 'ends_on' => '2027-01-31',
    ]);
    $this->refusalToAdd = function (string $local, int $minutes = 60): ?string {
        try {
            GroupClass::addOneOff($this->boxing, $this->main, $this->trainer, ($this->at)($local), $minutes, 12, null, $this->now);
        } catch (ClassRefused $refusal) {
            return $refusal->getMessage();
        }

        return null;
    };
});

it('refuses a class over the trainer\'s session, another class of theirs, or their time off', function () {
    $this->pack->book(($this->at)('2026-12-02 09:00'), 60, $this->owner, $this->now);
    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-10'), null, $this->owner, $this->now);

    expect(($this->refusalToAdd)('2026-12-02 08:30'))->toBe('The trainer has a personal training session at 2 Dec 2026, 09:00.')
        ->and(($this->refusalToAdd)('2026-12-02 10:00'))->toBeNull()
        ->and(($this->refusalToAdd)('2026-12-02 10:30'))->toBe('The trainer teaches another class at 2 Dec 2026, 10:00.')
        ->and(($this->refusalToAdd)('2026-12-10 18:00'))->toBe('The trainer is off on 10 Dec 2026.')
        ->and(GroupClass::query()->count())->toBe(1);
});

it('checks the trainer again only when a class\'s trainer or time changes', function () {
    $groupClass = GroupClass::addOneOff($this->boxing, $this->main, $this->trainer, ($this->at)('2026-12-02 18:00'), 60, 12, null, $this->now);
    $this->pack->book(($this->at)('2026-12-03 18:00'), 60, $this->owner, $this->now);

    $groupClass->change($this->trainer, ($this->at)('2026-12-02 18:30'), 60, 12, 'Studio 2', $this->now);

    expect(fn () => $groupClass->change($this->trainer, ($this->at)('2026-12-03 17:30'), 60, 12, null, $this->now))
        ->toThrow(ClassRefused::class, 'The trainer has a personal training session at 3 Dec 2026, 18:00.');

    // A session booked over the class before these checks doesn't stop changing its room.
    $groupClass->refresh()->forceFill(['starts_at' => ($this->at)('2026-12-03 18:00')])->save();
    $groupClass->change($this->trainer, $groupClass->starts_at, 60, 15, 'Studio 3', $this->now);

    expect($groupClass->refresh()->room)->toBe('Studio 3');
});

it('refuses a weekly slot whose coming days clash for the trainer, listing them', function () {
    $this->pack->book(($this->at)('2026-12-16 18:30'), 60, $this->owner, $this->now);
    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-23'), CarbonImmutable::parse('2026-12-24'), null, $this->owner, $this->now);
    $start = fn (string $time, ?string $endsOn = null): ClassSchedule => ClassSchedule::start($this->boxing, $this->main, $this->trainer, 3, $time, 60, 12, null, CarbonImmutable::parse('2026-12-01'), $endsOn === null ? null : CarbonImmutable::parse($endsOn), $this->owner, $this->now);

    expect(fn () => $start('18:00'))->toThrow(ClassRefused::class, 'The trainer is taken on 16 Dec 2026, 23 Dec 2026. Move what clashes, or choose another trainer.')
        ->and(ClassSchedule::query()->count())->toBe(0);

    TrainerTimeOff::query()->delete();
    $start('18:00', '2026-12-09');
    $start('07:00');

    expect(fn () => $start('07:30'))->toThrow(ClassRefused::class, 'The trainer is taken on 2 Dec 2026, 9 Dec 2026, 16 Dec 2026, 23 Dec 2026, 30 Dec 2026 and 48 more days. Move what clashes, or choose another trainer.')
        ->and(ClassSchedule::query()->count())->toBe(2);
});

it('makes a timetable class without the trainer on their day off', function () {
    $schedule = ClassSchedule::start($this->boxing, $this->main, $this->trainer, 3, '18:00', 60, 12, null, CarbonImmutable::parse('2026-12-01'), null, $this->owner, $this->now);
    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-16'), CarbonImmutable::parse('2026-12-16'), null, $this->owner, $this->now);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 00:30', 'Africa/Addis_Ababa'));

    $schedule->makeClassesAhead(CarbonImmutable::now());

    expect($schedule->classes()->orderBy('starts_at')->pluck('trainer_staff_id')->all())->toBe([$this->trainer->id, $this->trainer->id, null, $this->trainer->id]);
});

it('takes a trainer off their classes on their time off, asking the branch\'s managers to put someone else on', function () {
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $manager->assignToBranches($this->main);
    $receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $other = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $first = GroupClass::addOneOff($this->boxing, $this->main, $this->trainer, ($this->at)('2026-12-10 07:00'), 60, 12, null, $this->now);
    $second = GroupClass::addOneOff($this->boxing, $this->main, $this->trainer, ($this->at)('2026-12-11 18:00'), 60, 12, null, $this->now);
    $later = GroupClass::addOneOff($this->boxing, $this->main, $this->trainer, ($this->at)('2026-12-12 07:00'), 60, 12, null, $this->now);
    $someoneElses = GroupClass::addOneOff($this->boxing, $this->main, $other, ($this->at)('2026-12-10 07:00'), 60, 12, null, $this->now);

    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-11'), 'Ill', $this->owner, $this->now);

    expect($first->refresh()->trainer_staff_id)->toBeNull()
        ->and($second->refresh()->trainer_staff_id)->toBeNull()
        ->and($first->cancelled_at)->toBeNull()
        ->and($later->refresh()->trainer_staff_id)->toBe($this->trainer->id)
        ->and($someoneElses->refresh()->trainer_staff_id)->toBe($other->id);

    Notification::assertSentTo([$this->owner, $manager], ClassesNeedATrainer::class, function (ClassesNeedATrainer $message, array $channels, Staff $staff): bool {
        $text = MessageText::forStaff($message->databaseType($staff), 'body', $message->toArray($staff)['details'], 'en');

        return str_contains($text, 'is off, so 2 classes at') && str_contains($text, 'the first Boxing on')
            && $message->toArray($staff)['data'] === ['group_class_id' => (string) GroupClass::query()->orderBy('starts_at')->where('trainer_staff_id', null)->firstOrFail()->id];
    });
    Notification::assertNotSentTo($receptionist, ClassesNeedATrainer::class);
});

it('tells the managers of a timetable class made without its trainer', function () {
    $schedule = ClassSchedule::start($this->boxing, $this->main, $this->trainer, 3, '18:00', 60, 12, null, CarbonImmutable::parse('2026-12-01'), null, $this->owner, $this->now);
    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-16'), CarbonImmutable::parse('2026-12-16'), null, $this->owner, $this->now);
    Notification::assertNothingSentTo($this->owner);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 00:30', 'Africa/Addis_Ababa'));

    $schedule->makeClassesAhead(CarbonImmutable::now());

    Notification::assertSentTo($this->owner, ClassesNeedATrainer::class);
});
