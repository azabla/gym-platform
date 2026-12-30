<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Attendance\Access\AccessEvaluator;
use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\ClassSoon;
use App\Notifications\MessageText;
use App\Notifications\TrainingSessionSoon;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 08:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc();
    $this->session = fn (string $local): TrainingSession => TrainingSession::factory()
        ->for(TrainingPack::factory()->for($this->member), 'pack')
        ->create(['starts_at' => ($this->at)($local)]);
    $this->booking = function (string $local): ClassBooking {
        $class = GroupClass::factory()->for($this->branch)->for(ClassType::factory()->for($this->gym), 'classType')->create(['starts_at' => ($this->at)($local)]);
        $booking = (new ClassBooking)->forceFill(['group_class_id' => $class->id, 'member_id' => $this->member->id, 'status' => 'booked']);
        $booking->save();

        return $booking;
    };
});

it('starts every gym with the numbers it had before', function () {
    $rules = GymRules::of($this->gym);

    expect($rules->exists)->toBeFalse()
        ->and($rules->class_cancel_hours)->toBe(2)
        ->and($rules->session_cancel_hours)->toBe(12)
        ->and($rules->class_reminder_hours)->toBe(2)
        ->and($rules->session_reminder_hours)->toBe(2)
        ->and($rules->check_in_again_minutes)->toBe(5)
        ->and($rules->inside_minutes)->toBe(90);
});

it('lets members cancel until the hours the gym set, also what they booked before', function () {
    $booking = ($this->booking)('2026-12-01 14:00');
    $session = ($this->session)('2026-12-01 14:00');
    $class = $booking->groupClass()->firstOrFail();
    $refusals = fn (): array => [
        $booking->refusalToCancel($class, byTheMember: true, now: CarbonImmutable::now()) === null,
        $session->refusalToCancel(byTheMember: true, now: CarbonImmutable::now()) === null,
    ];

    expect($refusals())->toBe([true, false]);

    GymRules::of($this->gym)->set(['class_cancel_hours' => 7, 'session_cancel_hours' => 6], $this->owner);

    expect($refusals())->toBe([false, true])
        ->and($booking->refusalToCancel($class, byTheMember: true, now: CarbonImmutable::now())?->getMessage())->toContain('7 hours before')
        ->and($booking->refusalToCancel($class, byTheMember: false, now: CarbonImmutable::now()))->toBeNull();
});

it('leaves another gym with its own numbers', function () {
    $other = Organization::factory()->create();

    GymRules::of($this->gym)->set(['class_cancel_hours' => 24], $this->owner);

    expect(GymRules::of($other)->class_cancel_hours)->toBe(2)
        ->and(GymRules::of($this->gym)->class_cancel_hours)->toBe(24);
});

it('reminds members at the hours before the gym set, naming the day when it is not today', function () {
    ($this->booking)('2026-12-02 09:00');
    ($this->session)('2026-12-02 09:00');
    GymRules::of($this->gym)->set(['class_reminder_hours' => 24, 'session_reminder_hours' => 24], $this->owner);

    $this->artisan('classes:remind');
    $this->artisan('training:remind-sessions');
    Notification::assertNothingSent();

    $this->travelTo(($this->at)('2026-12-01 09:00'));
    $this->artisan('classes:remind');
    $this->artisan('training:remind-sessions');

    Notification::assertSentTo($this->member, function (ClassSoon $reminder) {
        $details = $reminder->toArray($this->member)['details'];

        return str_ends_with(MessageText::body('class_reminder', $details, 'en'), 'starts at 09:00 on 2 December 2026.')
            && ! str_contains(MessageText::body('class_reminder', $details, 'am'), ':when');
    });
    Notification::assertSentToTimes($this->member, TrainingSessionSoon::class, 1);
});

it('reminds someone who booked after the reminder went out two hours before instead', function () {
    GymRules::of($this->gym)->set(['class_reminder_hours' => 24, 'session_reminder_hours' => 24], $this->owner);
    ($this->booking)('2026-12-01 14:00');
    ($this->session)('2026-12-01 14:00');

    $this->artisan('classes:remind');
    $this->artisan('training:remind-sessions');
    Notification::assertNothingSent();

    $this->travelTo(($this->at)('2026-12-01 12:00'));
    $this->artisan('classes:remind');
    $this->artisan('training:remind-sessions');

    Notification::assertSentToTimes($this->member, ClassSoon::class, 1);
    Notification::assertSentToTimes($this->member, TrainingSessionSoon::class, 1);
});

it('sends no reminders the gym turned off', function () {
    GymRules::of($this->gym)->set(['class_reminder_hours' => null, 'session_reminder_hours' => null], $this->owner);
    ($this->booking)('2026-12-01 09:00');
    ($this->session)('2026-12-01 09:00');

    $this->artisan('classes:remind');
    $this->artisan('training:remind-sessions');

    Notification::assertNothingSent();
});

it('reads reminders kept from before they named their day', function () {
    expect(MessageText::body('class_reminder', ['class' => 'Boxing', 'branch' => 'Bole', 'gym' => 'Demo', 'at' => '09:00'], 'en'))
        ->toBe('Your class, Boxing at Bole, Demo, starts at 09:00 today.');
});

it('lets the same member in again, and counts members inside, by the gym\'s minutes', function () {
    Membership::factory()->for($this->member)->for(Plan::factory()->for($this->gym))->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-30']);
    CheckIn::factory()->for($this->member)->for($this->branch)->create(['checked_in_at' => CarbonImmutable::now()->subMinutes(30)]);
    $denial = fn (): ?CheckInDenial => app(AccessEvaluator::class)->evaluate($this->member, $this->branch)->denial;

    expect($denial())->toBeNull()
        ->and(CheckIn::insideNow(null))->toBe([$this->branch->id => 1]);

    GymRules::of($this->gym)->set(['check_in_again_minutes' => 60, 'inside_minutes' => 20], $this->owner);

    expect($denial())->toBe(CheckInDenial::AlreadyCheckedIn)
        ->and(CheckIn::insideNow(null))->toBe([]);
});

it('logs who changed a number, what it was and what it is, and only what changed', function () {
    GymRules::of($this->gym)->set(['class_cancel_hours' => 4, 'session_cancel_hours' => 12, 'class_reminder_hours' => null], $this->owner);
    GymRules::of($this->gym)->set(['class_cancel_hours' => 4], $this->owner);

    $record = ActivityRecord::query()->where('action', ActivityAction::GymRulesSet)->sole();

    expect($record->staff_id)->toBe($this->owner->id)
        ->and(MoneyLogText::of($record))->toBe('Members cancel a class in the app until: 4 hours before (was 2 hours before) · Reminder of a class: Off (was 2 hours before)');
});

it('refuses a number out of range', function (string $rule, int|string|null $value) {
    expect(fn () => GymRules::of($this->gym)->set([$rule => $value], $this->owner))->toThrow(InvalidArgumentException::class)
        ->and(GymRules::query()->count())->toBe(0);
})->with([
    ['class_cancel_hours', 73],
    ['class_cancel_hours', null],
    ['class_reminder_hours', 0],
    ['check_in_again_minutes', 241],
    ['inside_minutes', 14],
    ['annual_leave_days', 61],
    ['leave_year_starts', 'tir'],
    ['leave_year_starts', null],
]);
