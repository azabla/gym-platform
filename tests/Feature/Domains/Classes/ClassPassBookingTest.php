<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Enums\ClassPassStatus;
use App\Domains\Classes\Events\ClassPlaceGiven;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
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
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $this->desk = Staff::factory()->for($this->gym)->create();
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 2]);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->pass = fn (?ClassPassType $type = null, array $attributes = []): ClassPass => ClassPass::factory()->for($this->member)->ofType($type ?? $this->passType)->create(['starts_on' => '2026-12-01', 'ends_on' => '2027-01-29', ...$attributes]);
    $this->class = fn (string $local = '2026-12-02 18:00', ?ClassType $type = null, int $capacity = 20, ?Branch $branch = null): GroupClass => GroupClass::factory()->for($type ?? $this->boxing, 'classType')
        ->create(['branch_id' => ($branch ?? $this->main)->id, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc(), 'capacity' => $capacity]);
});

it('books with a pass when no plan covers the class, holding a class until cancelled, using it when marked', function () {
    $pass = ($this->pass)();
    $first = ($this->class)();
    $second = ($this->class)('2026-12-03 18:00');

    $booking = $first->book($this->member, null, $this->now);

    expect($booking->class_pass_id)->toBe($pass->id)
        ->and($pass->refresh()->classesHeld())->toBe(1)
        ->and($pass->classesLeftToBook())->toBe(1);

    $booking->cancel(null, $this->now);

    expect($pass->refresh()->classesLeftToBook())->toBe(2);

    $again = $first->book($this->member, null, $this->now);
    $second->book($this->member, $this->desk, $this->now);

    expect(fn () => ($this->class)('2026-12-04 18:00')->book($this->member, null, $this->now))
        ->toThrow(ClassRefused::class, 'No class is left on the member\'s class pass. Sell another, or cancel a place booked with it.');

    $this->travelTo(CarbonImmutable::parse('2026-12-02 18:30', 'Africa/Addis_Ababa'));
    $again->refresh()->mark(ClassBookingStatus::NoShow, $this->desk, CarbonImmutable::now());

    expect($pass->refresh()->classesUsed())->toBe(1)
        ->and($pass->classesLeft())->toBe(1)
        ->and($pass->statusOn(CarbonImmutable::parse('2026-12-02')))->toBe(ClassPassStatus::Active);
});

it('uses the plan first, and the pass ending soonest that covers the class at its branch on its day', function () {
    $yogaOnly = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 5]);
    $yogaOnly->coverOnly($this->yoga);
    $boleOnly = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 5]);
    $boleOnly->makeAvailableOnlyAt($this->bole);
    $later = ($this->pass)(null, ['ends_on' => '2027-01-29']);
    $sooner = ($this->pass)(null, ['ends_on' => '2026-12-20']);
    ($this->pass)($yogaOnly);
    ($this->pass)($boleOnly);
    ($this->pass)(null, ['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30']);

    expect(($this->class)()->book($this->member, null, $this->now)->class_pass_id)->toBe($sooner->id)
        ->and(($this->class)('2026-12-24 18:00')->book($this->member, null, $this->now)->class_pass_id)->toBe($later->id);

    $plan = Plan::factory()->for($this->gym)->create();
    Membership::factory()->for($this->member)->for($plan)->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-31']);

    expect(($this->class)('2026-12-05 09:00')->book($this->member, null, $this->now)->class_pass_id)->toBeNull();
});

it('refuses a member with neither a plan nor a pass covering the class, or whose pass is cancelled', function () {
    $pass = ($this->pass)();
    $pass->cancel($this->desk, 'Mistake');

    expect(($this->class)()->refusalToBook($this->member, $this->now)?->getMessage())->toBe('No valid membership or class pass that day includes this class at this branch.');
});

it('takes the class off the pass only when a waiting place is given, skipping those with none left', function () {
    Event::fake([ClassPlaceGiven::class]);
    $full = ($this->class)('2026-12-02 18:00', null, 1);
    $taker = Member::factory()->for($this->main, 'homeBranch')->create();
    ClassPass::factory()->for($taker)->ofType($this->passType)->create(['starts_on' => '2026-12-01', 'ends_on' => '2027-01-29']);
    $placeTaken = $full->book($taker, null, $this->now);

    $pass = ($this->pass)(null, ['classes_count' => 1]);
    $waiting = $full->book($this->member, null, $this->now);

    expect($waiting->status)->toBe(ClassBookingStatus::Waiting)
        ->and($waiting->class_pass_id)->toBeNull()
        ->and($pass->refresh()->classesLeftToBook())->toBe(1);

    // The member uses their one class elsewhere while waiting, then a third joins the list.
    ($this->class)('2026-12-03 18:00')->book($this->member, null, $this->now);
    $third = Member::factory()->for($this->main, 'homeBranch')->create();
    ClassPass::factory()->for($third)->ofType($this->passType)->create(['starts_on' => '2026-12-01', 'ends_on' => '2027-01-29']);
    $thirdWaiting = $full->book($third, null, $this->now);

    $placeTaken->cancel(null, $this->now);

    expect($waiting->refresh()->status)->toBe(ClassBookingStatus::Waiting)
        ->and($thirdWaiting->refresh()->status)->toBe(ClassBookingStatus::Booked)
        ->and($thirdWaiting->class_pass_id)->not->toBeNull();

    Event::assertDispatched(ClassPlaceGiven::class, fn (ClassPlaceGiven $event): bool => $event->booking->is($thirdWaiting));
});
