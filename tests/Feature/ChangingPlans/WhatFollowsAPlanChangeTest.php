<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Insights\GymInsights;
use App\Notifications\PlanChangedForYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // With 12 of Monthly's 30 days left.
    $this->travelTo(CarbonImmutable::parse('2026-03-19 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->today = $this->gym->today();
    $this->plan = fn (string $name, string $price, int $days, ?int $visits = null): Plan => Plan::factory()->for($this->gym)
        ->create(['name' => $name, 'price' => Money::of($price), 'duration_count' => $days, 'duration_unit' => DurationUnit::Day, 'visit_limit' => $visits]);
    $this->monthlyPlan = ($this->plan)('Monthly', '2,500', 30);
    $this->threeMonths = ($this->plan)('3 Months', '6,500', 90);
    $this->monthly = Membership::sell($this->hana, $this->monthlyPlan, CarbonImmutable::parse('2026-03-01'), $this->manager);
    $this->pay = fn (Membership $membership, string $amount): Payment => Payment::receive($membership, Money::of($amount), PaymentMethod::Cash, null, $this->main, $this->today, $this->manager);
    $this->change = fn (Membership $membership, Plan $plan): Membership => PlanChange::make($membership, $plan, PriceChoice::full($plan->price), $this->manager, $this->today);
    $this->class = fn (ClassType $type, string $local, int $capacity = 20): GroupClass => GroupClass::factory()->for($type, 'classType')
        ->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc(), 'capacity' => $capacity]);
    $this->book = fn (GroupClass $class, ?Member $member = null): ClassBooking => $class->book($member ?? $this->hana, null, CarbonImmutable::now());
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $this->yoga->includeOnlyIn($this->monthlyPlan);
});

it('keeps places in classes the new plan includes, and gives the others to who is waiting', function () {
    $selam = Member::factory()->for($this->main, 'homeBranch')->create();
    Membership::sell($selam, $this->monthlyPlan, $this->today, $this->manager);
    $boxing = ($this->book)(($this->class)($this->boxing, '2026-03-21 18:00'));
    $yogaClass = ($this->class)($this->yoga, '2026-03-22 18:00', capacity: 1);
    $yoga = ($this->book)($yogaClass);
    $waiting = ($this->book)($yogaClass, $selam);

    $quote = PlanChange::quote($this->monthly, $this->threeMonths, PriceChoice::full($this->threeMonths->price), $this->today);
    ($this->change)($this->monthly, $this->threeMonths);

    expect(array_map(fn (ClassBooking $booking): int => $booking->id, $quote->places->lost))->toBe([$yoga->id])
        ->and($boxing->refresh()->status)->toBe(ClassBookingStatus::Booked)
        ->and($yoga->refresh()->status)->toBe(ClassBookingStatus::Cancelled)
        ->and($waiting->refresh()->status)->toBe(ClassBookingStatus::Booked);
});

it('keeps a place with a class pass that covers it, while the pass has classes left', function () {
    $first = ($this->book)(($this->class)($this->yoga, '2026-03-21 18:00'));
    $second = ($this->book)(($this->class)($this->yoga, '2026-03-22 18:00'));
    $pass = ClassPass::factory()->for($this->hana)->create(['classes_count' => 1]);

    ($this->change)($this->monthly, $this->threeMonths);

    expect($first->refresh()->status)->toBe(ClassBookingStatus::Booked)
        ->and($first->class_pass_id)->toBe($pass->id)
        ->and($second->refresh()->status)->toBe(ClassBookingStatus::Cancelled);
});

it('keeps places on a visit pack only for the visits it has', function () {
    $sameDay = [($this->book)(($this->class)($this->boxing, '2026-03-21 07:00')), ($this->book)(($this->class)($this->boxing, '2026-03-21 18:00'))];
    $nextDay = ($this->book)(($this->class)($this->boxing, '2026-03-22 18:00'));
    $tooMany = ($this->book)(($this->class)($this->boxing, '2026-03-23 18:00'));

    $pack = ($this->change)($this->monthly, ($this->plan)('2 visits', '400', 30, visits: 2));

    expect(array_map(fn (ClassBooking $booking): ClassBookingStatus => $booking->refresh()->status, [...$sameDay, $nextDay, $tooMany]))
        ->toBe([ClassBookingStatus::Booked, ClassBookingStatus::Booked, ClassBookingStatus::Booked, ClassBookingStatus::Cancelled])
        ->and(app(Visits::class)->heldOn($this->gym->timezone, $pack)[$pack->id])->toBe(2);
});

it('keeps places after a shorter plan ends when the membership queued next covers them', function () {
    Membership::sell($this->hana, $this->monthlyPlan, CarbonImmutable::parse('2026-03-31'), $this->manager);
    $yoga = ($this->book)(($this->class)($this->yoga, '2026-03-25 18:00'));

    ($this->change)($this->monthly, ($this->plan)('Day pass', '300', 1));

    expect($yoga->refresh()->status)->toBe(ClassBookingStatus::Booked);
});

it('counts a visit made today on the new plan only', function () {
    $tenVisits = ($this->plan)('10 visits', '1,000', 30, visits: 10);
    $selam = Member::factory()->for($this->main, 'homeBranch')->create();
    $old = Membership::sell($selam, $tenVisits, CarbonImmutable::parse('2026-03-01'), $this->manager);

    foreach (['2026-03-17 08:00', '2026-03-19 08:00'] as $moment) {
        CheckIn::factory()->for($selam)->for($this->main)->create(['membership_id' => $old->id, 'checked_in_at' => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa')]);
    }

    $new = ($this->change)($old, ($this->plan)('5 visits', '600', 30, visits: 5));

    expect(app(Visits::class)->usedOn($this->gym->timezone, $old, $new))->toBe([$old->id => 1, $new->id => 1]);
});

it('tells the member their plan, what came off, what is left to pay and the classes it doesn\'t include', function () {
    ($this->pay)($this->monthly, '2,500');
    ($this->book)(($this->class)($this->yoga, '2026-03-22 18:00'));

    ($this->change)($this->monthly, $this->threeMonths);

    Notification::assertSentTo($this->hana, PlanChangedForYou::class, fn (PlanChangedForYou $message): bool => $message->databaseType($this->hana) === 'plan_changed'
        && $message->toSms($this->hana) === 'Demo Gym: your plan is now 3 Months, until 16 June 2026. Taken off for what you didn\'t use: 1,000.00 ETB. Left to pay: 5,500.00 ETB. It doesn\'t include 1 class you booked, so your place was cancelled.');
});

it('tells the member what the gym will give back', function () {
    ($this->pay)($this->monthly, '2,500');

    ($this->change)($this->monthly, ($this->plan)('Day pass', '300', 1));

    Notification::assertSentTo($this->hana, PlanChangedForYou::class, fn (PlanChangedForYou $message): bool => $message->databaseType($this->hana) === 'plan_changed_with_refund'
        && $message->toSms($this->hana) === 'Demo Gym: your plan is now Day pass, until 19 March 2026, paid with what you didn\'t use. We will give you back 700.00 ETB.');
});

it('rewards who sent a friend once the plan their first was changed to is paid in full', function () {
    ReferralTerms::of($this->gym)->set('300', null);
    $sentBy = Member::factory()->for($this->main, 'homeBranch')->create();
    $rewards = fn (): int => PromoCode::query()->where('member_id', $sentBy->id)->count();
    $friend = Member::factory()->for($this->main, 'homeBranch')->create();
    Referrals::recordFor($friend, $sentBy);
    $first = Membership::sell($friend, $this->monthlyPlan, CarbonImmutable::parse('2026-03-01'), $this->manager);
    ($this->pay)($first, '1,000');

    $new = ($this->change)($first, $this->threeMonths);
    // The part used of the first plan is paid, but not yet the new one.
    ($this->pay)($first, '500');
    expect($rewards())->toBe(0);

    ($this->pay)($new, '6,500');
    expect($rewards())->toBe(1);
});

it('rewards them when the credit pays for the whole new plan', function () {
    ReferralTerms::of($this->gym)->set('300', null);
    $sentBy = Member::factory()->for($this->main, 'homeBranch')->create();
    $friend = Member::factory()->for($this->main, 'homeBranch')->create();
    Referrals::recordFor($friend, $sentBy);
    $first = Membership::sell($friend, $this->threeMonths, $this->today, $this->manager);
    ($this->pay)($first, '2,500');

    ($this->change)($first, $this->monthlyPlan);

    expect(PromoCode::query()->where('member_id', $sentBy->id)->count())->toBe(1);
});

it('leaves a changed membership out of the renewals', function () {
    ($this->change)($this->monthly, $this->threeMonths);

    expect(collect(app(GymInsights::class)->renewals($this->gym, 1, null))->last())->toMatchArray(['ended' => 0, 'renewed' => 0]);
});
