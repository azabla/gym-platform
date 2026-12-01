<?php

declare(strict_types=1);

use App\Domains\Attendance\Access\AccessEvaluator;
use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // Tuesday 1 December 2026, 10:00 where the gym is.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->desk = Staff::factory()->for($this->gym)->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->pack = Plan::factory()->for($this->gym)->create(['visit_limit' => 3]);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->membership = Membership::factory()->for($this->hana)->for($this->pack)->create(['starts_on' => '2026-11-25', 'ends_on' => '2026-12-24', 'visit_limit' => 3]);
    $this->class = fn (string $local): GroupClass => GroupClass::factory()->for($this->boxing, 'classType')
        ->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc(), 'capacity' => 20]);
    $this->checkIn = fn (string $local) => CheckIn::factory()->for($this->hana)->for($this->main)
        ->create(['membership_id' => $this->membership->id, 'checked_in_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')]);
    $this->visits = fn (): array => [
        'used' => app(Visits::class)->usedOn('Africa/Addis_Ababa', $this->membership)[$this->membership->id],
        'held' => app(Visits::class)->heldOn('Africa/Addis_Ababa', $this->membership)[$this->membership->id],
    ];
});

it('uses a visit for a class marked came or no-show, once a day with a check-in, and holds one while booked', function () {
    ($this->checkIn)('2026-11-28 07:00');
    $sameDay = ($this->class)('2026-11-28 18:00')->book($this->hana, $this->desk, CarbonImmutable::parse('2026-11-27 10:00'));
    $missed = ($this->class)('2026-11-29 18:00')->book($this->hana, $this->desk, CarbonImmutable::parse('2026-11-27 10:00'));
    $sameDay->mark(ClassBookingStatus::Attended, $this->desk, CarbonImmutable::now());
    $missed->mark(ClassBookingStatus::NoShow, $this->desk, CarbonImmutable::now());
    ($this->class)('2026-12-03 18:00')->book($this->hana, null, CarbonImmutable::now());

    expect(($this->visits)())->toBe(['used' => 2, 'held' => 1]);
});

it('keeps the visit a booked class holds: the door turns away another day, but lets in the class\'s day', function () {
    ($this->checkIn)('2026-11-26 07:00');
    ($this->checkIn)('2026-11-27 07:00');
    ($this->class)('2026-12-03 18:00')->book($this->hana, null, CarbonImmutable::now());
    $door = app(AccessEvaluator::class);

    expect($door->evaluate($this->hana, $this->main, CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'))->denial)->toBe(CheckInDenial::VisitsUsedUp)
        ->and($door->evaluate($this->hana, $this->main, CarbonImmutable::parse('2026-12-03 17:30', 'Africa/Addis_Ababa'))->allows())->toBeTrue();
});

it('gives the visit back when the booking or the class is cancelled, and holds nothing for a class left unmarked', function () {
    $booking = ($this->class)('2026-12-03 18:00')->book($this->hana, null, CarbonImmutable::now());
    $cancelledClass = ($this->class)('2026-12-04 18:00');
    $cancelledClass->book($this->hana, null, CarbonImmutable::now());
    ($this->class)('2026-12-01 07:00')->book($this->hana, $this->desk, CarbonImmutable::parse('2026-11-30 10:00'));

    expect(($this->visits)())->toBe(['used' => 0, 'held' => 2]);

    $booking->cancel(null, CarbonImmutable::now());
    $cancelledClass->cancel($this->desk, 'The trainer is ill', CarbonImmutable::now());

    expect(($this->visits)())->toBe(['used' => 0, 'held' => 0]);
});
