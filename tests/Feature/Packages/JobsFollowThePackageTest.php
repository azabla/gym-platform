<?php

declare(strict_types=1);

use App\Domains\Announcements\Models\Announcement;
use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Notifications\SomeoneIsLate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/*
 * The scheduled work, clocking in and pay at a gym that had everything and
 * whose platform plan now leaves features out (ADR 0081).
 */

beforeEach(function () {
    Notification::fake();
    // A Tuesday.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa');
    $this->moveTo = function (Feature ...$features): void {
        $plan = PlatformPlan::factory()->including(array_values($features))->create();
        GymSubscription::of($this->gym) === null
            ? GymSubscription::start($this->gym, new SubscriptionTerms($plan))
            : GymSubscription::of($this->gym)->change(new SubscriptionTerms($plan));
    };
    $this->runAt = function (string $command, string $moment): void {
        $this->travelTo(($this->at)($moment));
        app(CurrentOrganization::class)->clear();
        $this->artisan($command)->assertSuccessful();
        actingAsOrganization($this->gym);
    };
});

it('makes weekly classes until the last pass or membership sold for them ends, then stops', function () {
    $yoga = ClassType::factory()->for($this->gym)->create(['in_every_plan' => true]);
    ClassSchedule::start($yoga, $this->main, null, 2, '18:00', 60, 20, null, CarbonImmutable::parse('2026-12-01'), null, $this->owner, CarbonImmutable::now());
    $lastDay = fn (): ?string => GroupClass::query()->max('starts_at') === null ? null : CarbonImmutable::parse((string) GroupClass::query()->max('starts_at'))->toDateString();
    $plan = Plan::factory()->for($this->gym)->create();
    Membership::factory()->for($this->member)->for($plan)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-22']);
    ($this->moveTo)();
    // A membership sold once the plan had no classes doesn't keep them going.
    $this->travelTo(($this->at)('2026-12-03 10:00'));
    Membership::factory()->for(Member::factory()->for($this->main, 'homeBranch')->create())->for($plan)->create(['starts_on' => '2026-12-03', 'ends_on' => '2027-03-01']);

    expect($lastDay())->toBe('2026-12-08');

    ($this->runAt)('classes:make-ahead', '2026-12-14 02:00');
    expect($lastDay())->toBe('2026-12-22');

    ($this->runAt)('classes:make-ahead', '2026-12-23 02:00');
    expect($lastDay())->toBe('2026-12-22');

    // Back on a plan with classes, they are made as before.
    ($this->moveTo)(Feature::Classes);
    ($this->runAt)('classes:make-ahead', '2026-12-24 02:00');
    expect($lastDay())->toBe('2027-01-05');
});

it('counts a class pass while it has classes left', function () {
    ClassType::factory()->for($this->gym)->create(['in_every_plan' => false]);
    $pass = ClassPass::sell($this->member, ClassPassType::factory()->for($this->gym)->create(['classes_count' => 1, 'valid_days' => 30]), $this->main, $this->owner);
    ($this->moveTo)();
    expect(ClassSchedule::lastDayStillUsed($this->gym)?->toDateString())->toBe($pass->ends_on->toDateString());

    $pass->cancel($this->owner, 'Moved away');
    expect(ClassSchedule::lastDayStillUsed($this->gym))->toBeNull();
});

it('stops repeating offers, announcements and invoices, and takes them up again without those missed', function () {
    $audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));
    $weekly = new Repetition('weekly', 3, '09:00', 'Africa/Addis_Ababa', '2026-12-01');
    RepeatingOffer::start($this->owner, $audience, $weekly, 'Come back', '25%', validDays: 10);
    RepeatingAnnouncement::start($this->owner, $audience, $weekly, 'We miss you', 'Come back this week.');
    RepeatingInvoice::start($this->owner, $this->member, $this->main, [['description' => 'Locker', 'quantity' => 1, 'unit_price' => Money::of('300')]], new Repetition('monthly', 5, RepeatingInvoice::RAISED_AT, 'Africa/Addis_Ababa', '2026-12-01'), 5, null);
    $made = fn (): array => [ScheduledOffer::query()->count(), Announcement::query()->count(), Invoice::query()->count()];
    $before = $made();
    ($this->moveTo)();

    ($this->runAt)('repeats:make-due', '2026-12-08 12:00');
    ($this->runAt)('invoices:raise-due', '2026-12-05 08:30');
    expect($made())->toBe($before);

    ($this->moveTo)(Feature::Offers, Feature::Invoices);
    ($this->runAt)('repeats:make-due', '2026-12-29 12:00');
    ($this->runAt)('repeats:make-due', '2026-12-29 12:15');
    ($this->runAt)('invoices:raise-due', '2026-12-29 12:30');
    ($this->runAt)('invoices:raise-due', '2027-01-05 08:30');
    expect($made())->toBe([$before[0] + 1, $before[1] + 1, $before[2] + 1]);
});

it('lets staff clock out but not in, judges nobody late, and takes the shifts to come off the rota', function () {
    [$screen] = ClockInScreen::setUp($this->main, 'Tablet', $this->owner);
    $shift = fn (string $day): Shift => Shift::factory()->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'day' => $day, 'starts_at' => ($this->at)("{$day} 08:00")->utc(), 'ends_at' => ($this->at)("{$day} 16:00")->utc()]);
    $screen->forceFill(['created_at' => ($this->at)('2026-11-01 08:00')->utc()])->save();
    [$missedBefore, $today, $tomorrow, $nextWeek] = array_map($shift, ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-08']);
    ClockIn::in($this->hana, $this->main, $screen->code(CarbonImmutable::now()), CarbonImmutable::now());
    ($this->moveTo)();

    expect($screen->showsTheCode())->toBeTrue();
    ClockIn::out($this->hana, $screen->code(CarbonImmutable::now()), CarbonImmutable::now());
    expect($screen->showsTheCode())->toBeFalse()
        ->and(ClockInScreen::branchesOf($this->hana))->toBeEmpty()
        ->and(fn () => ClockIn::in($this->hana, $this->main, $screen->code(CarbonImmutable::now()), CarbonImmutable::now()))->toThrow(NotInPackage::class);

    ($this->runAt)('shifts:tell-who-is-late', '2026-12-02 09:00');
    Notification::assertNotSentTo($this->owner, SomeoneIsLate::class);
    expect(ShiftStandings::on($this->gym, $tomorrow, CarbonImmutable::now())->state)->toBe(ShiftState::NotChecked)
        ->and(ShiftStandings::on($this->gym, $today, CarbonImmutable::now())->minutesLate)->toBe(120)
        ->and(ShiftStandings::on($this->gym, $missedBefore, CarbonImmutable::now())->state)->toBe(ShiftState::Missed);

    ($this->runAt)('shifts:make-ahead', '2026-12-03 02:00');
    expect(Shift::query()->whereKey([$today->id, $tomorrow->id])->count())->toBe(2)
        ->and(Shift::query()->whereKey($nextWeek->id)->exists())->toBeFalse();
});

it('pays by the hour only with shifts', function () {
    ($this->moveTo)(Feature::StaffPay);
    $pay = fn (PayBasis $basis): PayTerms => PayTerms::setFor($this->hana, $basis, Money::of('60'), CarbonImmutable::parse('2026-12-01'), false, false, $this->owner);

    expect(fn () => $pay(PayBasis::Hourly))->toThrow(PayRefused::class, 'needs staff shifts')
        ->and($pay(PayBasis::Monthly)->basis)->toBe(PayBasis::Monthly);
});

it('posts no announcement to a saved audience without offers', function () {
    $audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));
    ($this->moveTo)();

    expect(fn () => Announcement::post($this->owner, 'Hello', 'Come back', audience: $audience))->toThrow(NotInPackage::class)
        ->and(Announcement::post($this->owner, 'Hello', 'We are open')->exists)->toBeTrue();
});
