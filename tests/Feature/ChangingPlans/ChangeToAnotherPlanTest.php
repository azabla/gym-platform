<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Memberships\Pricing\UnusedPart;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

beforeEach(function () {
    // Noon in Addis Ababa.
    $this->travelTo('2026-03-19 09:00:00');
    $this->gym = actingAsOrganization(Organization::factory()->create());
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->member = Member::factory()->for($this->bole, 'homeBranch')->create();
    $this->staff = Staff::factory()->for($this->gym)->create();
    $this->today = $this->gym->today();
    $this->monthly = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,500'), 'duration_count' => 30, 'duration_unit' => DurationUnit::Day]);
    $this->threeMonths = Plan::factory()->for($this->gym)->create(['name' => '3 Months', 'price' => Money::of('6,500'), 'duration_count' => 90, 'duration_unit' => DurationUnit::Day]);
    $this->sell = fn (Plan $plan, string $startsOn): Membership => Membership::sell($this->member, $plan, CarbonImmutable::parse($startsOn), $this->staff);
    $this->change = fn (Membership $membership, Plan $plan): Membership => $membership->changeTo($plan, PriceChoice::full($plan->price), $this->staff, $this->today);
});

it('ends the old plan yesterday and starts the new one today, leaving the unused part unowed', function () {
    // 1 to 30 March, so 12 of its 30 days are left, today included.
    $old = ($this->sell)($this->monthly, '2026-03-01');

    $new = ($this->change)($old, $this->threeMonths);
    $old->refresh();

    expect($old->ends_on->toDateString())->toBe('2026-03-18')
        ->and($old->statusOn($this->today))->toBe(MembershipStatus::Expired)
        ->and($old->changedTo->is($new))->toBeTrue()
        ->and($old->unusedValue())->toEqual(Money::of('1,000'))
        ->and($old->price)->toEqual(Money::of('2,500'))
        ->and($old->charged())->toEqual(Money::of('1,500'))
        ->and($new->starts_on->toDateString())->toBe('2026-03-19')
        ->and($new->ends_on->toDateString())->toBe('2026-06-16')
        ->and($new->price)->toEqual(Money::of('6,500'))
        ->and($new->changedFrom->is($old))->toBeTrue()
        ->and($new->soldBy->is($this->staff))->toBeTrue();
});

it('rounds the unused part down to a whole birr, but gives back the whole price when nothing is used', function (string $startsOn, string $worth) {
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('999.50'), 'duration_count' => 30, 'duration_unit' => DurationUnit::Day]);

    expect(UnusedPart::of(($this->sell)($plan, $startsOn), $this->today)->value)->toEqual(Money::of($worth));
})->with([
    'eleven days left' => ['2026-02-28', '366'],
    'its last day' => ['2026-02-18', '33'],
    'its first day' => ['2026-03-19', '999.50'],
    'still to come' => ['2026-04-01', '999.50'],
]);

it('leaves frozen days out of the unused part and ends the freezes', function () {
    $old = ($this->sell)($this->monthly, '2026-03-01');
    // Ten days frozen, five of them still to come, and two more next month.
    $old->freeze(CarbonImmutable::parse('2026-03-14'), CarbonImmutable::parse('2026-03-23'), 'Travelling.', $this->staff);
    $old->freeze(CarbonImmutable::parse('2026-04-02'), CarbonImmutable::parse('2026-04-03'), 'A wedding.', $this->staff);
    $old->refresh();

    // 13 days used, 17 left.
    $unused = UnusedPart::of($old, $this->today);
    ($this->change)($old, $this->threeMonths);
    $freezes = $old->refresh()->freezes;

    expect([$unused->days, $unused->daysLeft])->toBe([30, 17])
        ->and($unused->value)->toEqual(Money::of('1,416'))
        ->and($freezes)->toHaveCount(1)
        ->and($freezes->first()->ends_on->toDateString())->toBe('2026-03-18')
        ->and($old->unusedValue())->toEqual(Money::of('1,416'));
});

it('counts the smaller share of days and visits on a visit pack', function (int $visitsMade, string $worth) {
    $pack = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,000'), 'duration_count' => 30, 'duration_unit' => DurationUnit::Day, 'visit_limit' => 10]);
    $membership = ($this->sell)($pack, '2026-03-01');

    foreach (range(1, $visitsMade) as $day) {
        CheckIn::factory()->create([
            'organization_id' => $this->gym->id,
            'member_id' => $this->member->id,
            'membership_id' => $membership->id,
            'branch_id' => $this->bole->id,
            'checked_in_at' => $this->today->subDays($day - 1)->setTime(9, 0),
        ]);
    }

    expect(UnusedPart::of($membership, $this->today)->value)->toEqual(Money::of($worth));
})->with([
    'two visits made, so the days count' => [2, '400'],
    'eight made, so the visits count, but not today\'s, which is the new plan\'s' => [8, '300'],
    'all of them made by yesterday' => [11, '0'],
]);

it('cancels a plan changed on its first day, so the days are the new one\'s', function () {
    $old = ($this->sell)($this->monthly, '2026-03-19');

    $new = ($this->change)($old, $this->threeMonths);

    expect($old->refresh()->statusOn($this->today))->toBe(MembershipStatus::Cancelled)
        ->and($old->cancellation_reason)->toBe('Changed to 3 Months.')
        ->and($old->cancelledBy->is($this->staff))->toBeTrue()
        ->and($old->unusedValue())->toEqual(Money::of('2,500'))
        ->and($new->starts_on->toDateString())->toBe('2026-03-19');
});

it('starts the new plan when a membership still to come would have', function () {
    ($this->sell)($this->monthly, '2026-03-01');
    $next = ($this->sell)($this->monthly, '2026-03-31');

    $new = ($this->change)($next, $this->threeMonths);

    expect($next->refresh()->cancelled_at)->not->toBeNull()
        ->and($new->starts_on->toDateString())->toBe('2026-03-31')
        ->and($new->ends_on->toDateString())->toBe('2026-06-28');
});

it('moves the memberships queued after it to follow the new plan, with their freezes', function (int $days, string $startsOn, string $endsOn, string $frozenOn) {
    $old = ($this->sell)($this->monthly, '2026-03-01');
    $next = ($this->sell)($this->monthly, '2026-03-31');
    $next->freeze(CarbonImmutable::parse('2026-04-05'), CarbonImmutable::parse('2026-04-05'), 'Exams.', $this->staff);
    $afterThat = ($this->sell)($this->monthly, '2026-05-01');
    $plan = Plan::factory()->for($this->gym)->create(['duration_count' => $days, 'duration_unit' => DurationUnit::Day]);

    ($this->change)($old, $plan);
    $next->refresh();

    expect($next->starts_on->toDateString())->toBe($startsOn)
        ->and($next->ends_on->toDateString())->toBe($endsOn)
        ->and($next->freezes->first()->starts_on->toDateString())->toBe($frozenOn)
        ->and($afterThat->refresh()->starts_on->toDateString())->toBe($next->ends_on->addDay()->toDateString());
})->with([
    'a longer plan' => [90, '2026-06-17', '2026-07-17', '2026-06-22'],
    'a shorter plan' => [2, '2026-03-21', '2026-04-20', '2026-03-26'],
]);

it('sells the new plan at the price chosen, or at a discount staff typed', function () {
    $students = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Students']);
    $old = ($this->sell)($this->monthly, '2026-03-01');

    $new = $old->changeTo($this->threeMonths, PriceChoice::withGroup($this->threeMonths->price, $students->discount()->appliedTo($this->threeMonths->price), $students), $this->staff, $this->today);

    expect($new->discountGroup->is($students))->toBeTrue()
        ->and($new->price)->toEqual($students->discount()->appliedTo(Money::of('6,500')));

    $again = $new->changeTo($this->monthly, Discount::parse('500', 'A loyal member.', $this->monthly->price->currency), $this->staff, $this->today);

    expect($again->price)->toEqual(Money::of('2,000'))
        ->and($again->discount_reason)->toBe('A loyal member.')
        ->and($again->discountGroup)->toBeNull();
});

it('can\'t be changed when it is over, or to a plan the member can\'t have', function (Closure $change, string $message) {
    [$membership, $plan] = $change->call($this);

    expect($membership->refusalToChangeTo($plan, $this->today))->toBeInstanceOf(MembershipRefused::class)
        ->and($membership->refusalToChangeTo($plan, $this->today)->getMessage())->toBe($message);
})->with([
    'ended' => [fn () => [($this->sell)($this->monthly, '2026-02-01'), $this->threeMonths], 'This membership has already ended.'],
    'cancelled' => [function () {
        $membership = ($this->sell)($this->monthly, '2026-03-01');
        $membership->cancel($this->staff, 'Sold by mistake.');

        return [$membership, $this->threeMonths];
    }, 'This membership is cancelled.'],
    'the same plan' => [fn () => [($this->sell)($this->monthly, '2026-03-01'), $this->monthly], 'The member is already on this plan. Renew it instead.'],
    'a trial' => [fn () => [($this->sell)($this->monthly, '2026-03-01'), Plan::factory()->for($this->gym)->forTrials()->create()], 'This plan is for free trials. Start a trial from the lead instead, or sell another plan.'],
    'a plan of another branch' => [function () {
        $this->threeMonths->makeAvailableOnlyAt(Branch::factory()->for($this->gym)->create());

        return [($this->sell)($this->monthly, '2026-03-01'), $this->threeMonths];
    }, 'This plan isn\'t on sale at the member\'s home branch.'],
    'an archived plan' => [function () {
        $this->threeMonths->delete();

        return [($this->sell)($this->monthly, '2026-03-01'), $this->threeMonths];
    }, 'This plan isn\'t on sale at the member\'s home branch.'],
]);

it('refuses half a change, an unused part above the price and a change to another gym\'s membership', function (Closure $attributes, string $violated) {
    $membership = ($this->sell)($this->monthly, '2026-03-01');

    expect(fn () => $membership->forceFill($attributes->call($this))->save())->toThrow(QueryException::class, $violated);
})->with([
    'no membership named' => [fn () => ['unused_minor' => 100], 'memberships_change_complete'],
    'more than the price' => [fn () => ['unused_minor' => 250_001, 'changed_to_id' => ($this->sell)($this->monthly, '2026-05-01')->id], 'memberships_unused_within_price'],
    'another gym\'s' => [function () {
        $otherGym = Organization::factory()->create();

        return ['unused_minor' => 100, 'changed_to_id' => app(CurrentOrganization::class)->run($otherGym, fn (): int => Membership::factory()->for(
            Member::factory()->for(Branch::factory()->for($otherGym), 'homeBranch'),
        )->create()->id)];
    }, 'violates foreign key constraint'],
]);
