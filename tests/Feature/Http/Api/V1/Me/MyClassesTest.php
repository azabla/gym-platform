<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Notifications\ClassCancelledByTheGym;
use App\Notifications\ClassChanged;
use App\Notifications\ClassPlaceForYou;
use App\Notifications\ClassSoon;
use App\Notifications\MessageText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->monthly = Plan::factory()->for($this->gym)->create();
    $this->premium = Plan::factory()->for($this->gym)->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    app(CurrentOrganization::class)->run($this->gym, fn () => $this->yoga->includeOnlyIn($this->premium));
    $this->member = function (string $phone): Member {
        $member = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => $phone]);
        Membership::factory()->for($member)->for($this->monthly)->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-14']);

        return $member;
    };
    $this->class = fn (ClassType $classType, string $local, int $capacity = 20): GroupClass => GroupClass::factory()->for($classType, 'classType')
        ->create(['branch_id' => $this->main->id, 'capacity' => $capacity, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()]);
    $this->tigist = ($this->member)('0922 34 56 78');
});

function myClasses(string $route, array $parameters = []): string
{
    return route("api.v1.me.gyms.{$route}", ['organization' => 'demo-gym', ...$parameters]);
}

it('shows the timetable with places left and whether the member can book each', function () {
    ($this->class)($this->boxing, '2026-12-02 18:00', 10);
    ($this->class)($this->yoga, '2026-12-03 07:00');
    ($this->class)($this->boxing, '2026-12-30 18:00');
    actingAsMember($this->tigist);

    $this->getJson(myClasses('classes.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.class_type.name', 'Boxing')
        ->assertJsonPath('data.0.starts_at', '2026-12-02T18:00:00+03:00')
        ->assertJsonPath('data.0.cancel_until', '2026-12-02T16:00:00+03:00')
        ->assertJsonPath('data.0.places_left', 10)
        ->assertJsonPath('data.0.can_book', true)
        ->assertJsonPath('data.1.can_book', false)
        ->assertJsonPath('data.1.why_not', 'No valid membership or class pass that day includes this class at this branch.');
});

it('books a place, or the waiting list when full, and gives one up', function () {
    $groupClass = ($this->class)($this->boxing, '2026-12-02 18:00', 1);
    actingAsMember(($this->member)('0911 11 11 11'));
    $this->postJson(myClasses('classes.book', ['group_class' => $groupClass->id]))->assertCreated()->assertJsonPath('data.status', 'booked');

    actingAsMember($this->tigist);

    $id = $this->postJson(myClasses('classes.book', ['group_class' => $groupClass->id]))
        ->assertCreated()
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.can_cancel', true)
        ->json('data.id');

    $this->postJson(myClasses('classes.book', ['group_class' => $groupClass->id]))->assertJsonValidationErrors(['member_id']);

    $this->getJson(myClasses('class-bookings.index'))->assertOk()->assertJsonPath('data.0.class.class_type.name', 'Boxing');

    $this->postJson(myClasses('class-bookings.cancel', ['class_booking' => $id]))->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('tells the first waiting when a place frees up, and members when the gym changes or cancels a class', function () {
    $groupClass = ($this->class)($this->boxing, '2026-12-02 18:00', 1);
    $other = ($this->member)('0911 11 11 11');
    actingAsOrganization($this->gym);
    $first = $groupClass->book($other, null, CarbonImmutable::now());
    $groupClass->book($this->tigist, null, CarbonImmutable::now());

    $first->cancel(null, CarbonImmutable::now());
    Notification::assertSentTo($this->tigist, ClassPlaceForYou::class);

    $groupClass->change(null, CarbonImmutable::parse('2026-12-02 19:00', 'Africa/Addis_Ababa'), 60, 1, null, CarbonImmutable::now());
    Notification::assertSentTo($this->tigist, ClassChanged::class);

    $groupClass->cancel(Staff::factory()->for($this->gym)->owner()->create(), 'Power cut', CarbonImmutable::now());
    Notification::assertSentTo($this->tigist, ClassCancelledByTheGym::class, function (ClassCancelledByTheGym $notification): bool {
        return MessageText::body('class_cancelled', $notification->toArray($this->tigist)['details'], 'en') === 'Boxing at Main, Demo Gym, on 2 December 2026 at 19:00 is cancelled: Power cut';
    });
    Notification::assertNotSentTo($other, ClassCancelledByTheGym::class);
});

it('reminds members of a class they booked about two hours before, once, and nobody at a paused gym', function () {
    $soon = ($this->class)($this->boxing, '2026-12-01 11:30');
    $later = ($this->class)($this->boxing, '2026-12-01 18:00');
    actingAsOrganization($this->gym);
    $soon->book($this->tigist, null, CarbonImmutable::now());
    $later->book($this->tigist, null, CarbonImmutable::now());

    $this->artisan('classes:remind')->assertSuccessful();
    $this->artisan('classes:remind')->assertSuccessful();

    Notification::assertSentToTimes($this->tigist, ClassSoon::class, 1);
    expect(ClassBooking::query()->whereNotNull('reminded_at')->count())->toBe(1);

    $this->gym->suspend(User::factory()->create(), 'Unpaid');
    $this->travelTo(CarbonImmutable::parse('2026-12-01 16:30', 'Africa/Addis_Ababa'));
    $this->artisan('classes:remind')->assertSuccessful();

    Notification::assertSentToTimes($this->tigist, ClassSoon::class, 1);
    expect(ClassBooking::query()->where('status', ClassBookingStatus::Booked)->count())->toBe(2);
});
