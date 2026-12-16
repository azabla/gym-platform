<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\CashHandoverStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\CashHandedOver;
use App\Domains\Billing\Exceptions\CashHandoverRefused;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Event::fake([CashHandedOver::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->assignToBranches($this->main);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('5,000')]);
    $membership = Membership::sell(Member::factory()->for($this->main, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-12-16'), $this->hana);
    Payment::receive($membership, Money::of('5,000'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $this->hana);
});

it('takes cash handed over or banked off the giver\'s count, and keeps it with the count once closed', function () {
    $handed = CashHandover::handTo($this->hana, $this->main, Money::of('3,000'), $this->owner, 'Midday');
    CashHandover::bank($this->hana, $this->main, Money::of('1,000'), 'CBE-778899');

    $breakdown = CashCount::breakdownFor($this->hana, $this->main);
    expect($breakdown['handed_over']->format())->toBe('4,000.00 ETB')
        ->and($breakdown['expected']->format())->toBe('1,000.00 ETB')
        ->and($handed->status())->toBe(CashHandoverStatus::Waiting);

    $count = CashCount::close($this->hana, $this->main, Money::of('1,000'), null);
    expect($count->handedOver()->format())->toBe('4,000.00 ETB')
        ->and($handed->fresh()->cash_count_id)->toBe($count->id)
        ->and(ActivityRecord::query()->where('action', ActivityAction::CashHandedOver)->sole()->details['to'])->toBe($this->owner->user->name);
});

it('refuses nothing, a branch not theirs, a receiver who doesn\'t take cash, and banking without a reference', function () {
    expect(fn () => CashHandover::handTo($this->hana, $this->main, Money::of('0'), $this->owner))->toThrow(CashHandoverRefused::class, 'Enter how much cash you handed over.')
        ->and(fn () => CashHandover::handTo($this->hana, $this->bole, Money::of('100'), $this->owner))->toThrow(CashHandoverRefused::class, 'Choose a branch you work at.')
        ->and(fn () => CashHandover::handTo($this->hana, $this->main, Money::of('100'), $this->trainer))->toThrow(CashHandoverRefused::class)
        ->and(fn () => CashHandover::handTo($this->owner, $this->main, Money::of('100'), $this->owner))->toThrow(CashHandoverRefused::class)
        ->and(fn () => CashHandover::bank($this->hana, $this->main, Money::of('100'), ' '))->toThrow(CashHandoverRefused::class, 'Enter the bank\'s reference for the deposit.');
});

it('is confirmed once, only by the person it was handed to', function () {
    $handed = CashHandover::handTo($this->hana, $this->main, Money::of('3,000'), $this->owner);

    expect(fn () => $handed->confirm($this->hana))->toThrow(CashHandoverRefused::class, 'Only the person it was handed to confirms it.');

    $handed->confirm($this->owner);
    expect($handed->status())->toBe(CashHandoverStatus::Confirmed)
        ->and(fn () => $handed->confirm($this->owner))->toThrow(CashHandoverRefused::class, 'This handover is already confirmed, cancelled or counted.');
});

it('is cancelled with a reason until it is confirmed or counted, and then no longer comes off the count', function () {
    $handed = CashHandover::handTo($this->hana, $this->main, Money::of('3,000'), $this->owner);
    expect(fn () => $handed->cancel($this->hana, ''))->toThrow(CashHandoverRefused::class, 'Say why it is cancelled.');

    $handed->cancel($this->hana, 'Wrong amount.');
    expect(CashCount::breakdownFor($this->hana, $this->main)['handed_over']->isZero())->toBeTrue()
        ->and(ActivityRecord::query()->where('action', ActivityAction::CashHandoverCancelled)->sole()->flagged)->toBeTrue();

    $banked = CashHandover::bank($this->hana, $this->main, Money::of('1,000'), 'CBE-1');
    CashCount::close($this->hana, $this->main, Money::of('4,000'), null);
    expect(fn () => $banked->fresh()->cancel($this->owner, 'Too late.'))->toThrow(CashHandoverRefused::class);
});

it('flags a person\'s handover not confirmed within a day, once', function () {
    $handed = CashHandover::handTo($this->hana, $this->main, Money::of('3,000'), $this->owner);
    expect($handed->flagUnconfirmed())->toBeFalse('not a day yet');

    $this->travelTo(CarbonImmutable::parse('2026-12-17 12:30', 'Africa/Addis_Ababa'));
    expect($handed->flagUnconfirmed())->toBeTrue()
        ->and($handed->flagUnconfirmed())->toBeFalse()
        ->and(ActivityRecord::query()->where('action', ActivityAction::CashHandoverUnconfirmed)->sole()->flagged)->toBeTrue();
});

it('shows a receptionist the handovers they gave, a receiver those to them, and owners all', function () {
    $hanas = CashHandover::handTo($this->hana, $this->main, Money::of('100'), $this->owner);
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $manager->assignToBranches($this->bole);
    $managers = CashHandover::bank($manager, $this->bole, Money::of('100'), 'CBE-2');

    expect(CashHandover::query()->seenBy($this->hana)->pluck('id')->all())->toBe([$hanas->id])
        ->and(CashHandover::query()->seenBy($manager)->pluck('id')->all())->toBe([$managers->id])
        ->and(CashHandover::query()->seenBy($this->owner)->count())->toBe(2);
});
