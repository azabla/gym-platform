<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceGiven;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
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
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->monthly = Plan::factory()->for($this->gym)->create();
    $this->premium = Plan::factory()->for($this->gym)->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->desk = Staff::factory()->for($this->gym)->create();
    $this->member = fn (?Plan $plan = null): Member => tap(Member::factory()->for($this->main, 'homeBranch')->create(), fn (Member $member) => Membership::factory()->for($member)->for($plan ?? $this->monthly)->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-14']));
    $this->class = fn (string $local = '2026-12-02 18:00', int $capacity = 20, ?Branch $branch = null): GroupClass => GroupClass::factory()->for($this->boxing, 'classType')
        ->create(['branch_id' => ($branch ?? $this->main)->id, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc(), 'capacity' => $capacity]);
});

it('books a member whose membership that day includes the class, once', function () {
    $hana = ($this->member)();
    $groupClass = ($this->class)();

    $booking = $groupClass->book($hana, null, $this->now);

    expect($booking->status)->toBe(ClassBookingStatus::Booked)
        ->and($booking->booked_by_staff_id)->toBeNull()
        ->and($groupClass->bookedCount())->toBe(1);

    expect(fn () => $groupClass->book($hana, $this->desk, $this->now))->toThrow(ClassRefused::class, 'This member already has a place in this class.');
});

it('refuses a member whose plan doesn\'t include the class, whose membership is frozen or not for the branch, or who has another class then', function () {
    $this->boxing->includeOnlyIn($this->premium);
    $groupClass = ($this->class)();
    $monthly = ($this->member)();
    $premium = ($this->member)($this->premium);

    expect($groupClass->refusalToBook($monthly, $this->now)?->field)->toBe('member_id')
        ->and($groupClass->refusalToBook($premium, $this->now))->toBeNull();

    $frozen = ($this->member)($this->premium);
    Membership::query()->where('member_id', $frozen->id)->sole()->freeze(CarbonImmutable::parse('2026-12-02'), CarbonImmutable::parse('2026-12-03'), 'Travel', $this->desk);

    expect($groupClass->refusalToBook($frozen, $this->now)?->getMessage())->toBe('No valid membership or class pass that day includes this class at this branch.');

    $boleOnly = ($this->member)($this->premium);
    $membership = Membership::query()->where('member_id', $boleOnly->id)->sole();
    $membership->forceFill(['valid_at_all_branches' => false])->save();
    $membership->branches()->attach($this->bole->id, ['organization_id' => $this->gym->id]);

    expect($groupClass->refusalToBook($boleOnly, $this->now))->not->toBeNull();

    $overlapping = ($this->class)('2026-12-02 18:30');
    $groupClass->book($premium, null, $this->now);

    expect($overlapping->refusalToBook($premium, $this->now)?->getMessage())->toBe('This member has another class then.');
});

it('puts members on the waiting list when full, giving a freed place to the first waiting', function () {
    Event::fake([ClassPlaceGiven::class]);
    $groupClass = ($this->class)('2026-12-02 18:00', 1);
    $first = $groupClass->book(($this->member)(), null, $this->now);
    $second = $groupClass->book(($this->member)(), null, $this->now);
    $third = $groupClass->book(($this->member)(), null, $this->now);

    expect($second->status)->toBe(ClassBookingStatus::Waiting)
        ->and($groupClass->waitingCount())->toBe(2);

    $first->cancel(null, $this->now);

    expect($second->refresh()->status)->toBe(ClassBookingStatus::Booked)
        ->and($third->refresh()->status)->toBe(ClassBookingStatus::Waiting);
    Event::assertDispatched(ClassPlaceGiven::class, fn (ClassPlaceGiven $event): bool => $event->booking->is($second));

    $groupClass->change(null, $groupClass->starts_at, 60, 2, null, $this->now);

    expect($third->refresh()->status)->toBe(ClassBookingStatus::Booked);

    expect(fn () => $groupClass->change(null, $groupClass->starts_at, 60, 1, null, $this->now))->toThrow(ClassRefused::class, '2 members are booked already. Keep at least that many places.');
});

it('lets a member give up a place up to two hours before, staff until it starts', function () {
    $groupClass = ($this->class)('2026-12-01 11:30');
    $booking = $groupClass->book(($this->member)(), null, $this->now);

    expect(fn () => $booking->cancel(null, $this->now))->toThrow(ClassRefused::class, 'A class can be cancelled in the app up to 2 hours before. Call the gym.');

    $booking->cancel($this->desk, $this->now);

    expect($booking->refresh()->status)->toBe(ClassBookingStatus::Cancelled)
        ->and($groupClass->bookedCount())->toBe(0);
});

it('takes no bookings on a class cancelled or started', function () {
    $groupClass = ($this->class)();
    $groupClass->cancel($this->desk, 'Power cut', $this->now);

    expect($groupClass->refusalToBook(($this->member)(), $this->now)?->getMessage())->toBe('This class is cancelled.')
        ->and(($this->class)('2026-12-01 09:00')->refusalToBook(($this->member)(), $this->now)?->getMessage())->toBe('This class has already started.');
});
