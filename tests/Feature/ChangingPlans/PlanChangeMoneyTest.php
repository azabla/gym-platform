<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Insights\GymInsights;
use App\Reports\DailyClosing;
use App\Reports\MoneyLogText;
use App\Reports\PaymentsReport;
use App\Reports\ReportPeriod;
use App\Reports\TakingsByStaffReport;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // Noon in Addis Ababa, with 12 of Monthly's 30 days left.
    $this->travelTo('2026-03-19 09:00:00');
    $this->gym = actingAsOrganization(Organization::factory()->create());
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Member::factory()->for($this->bole, 'homeBranch')->create();
    $this->receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->today = $this->gym->today();
    $this->plan = fn (string $name, string $price, int $days): Plan => Plan::factory()->for($this->gym)->create(['name' => $name, 'price' => Money::of($price), 'duration_count' => $days, 'duration_unit' => DurationUnit::Day]);
    $this->threeMonths = ($this->plan)('3 Months', '6,500', 90);
    $this->monthly = Membership::sell($this->hana, ($this->plan)('Monthly', '2,500', 30), CarbonImmutable::parse('2026-03-01'), $this->receptionist);
    $this->pay = fn (Membership $membership, string $amount, PaymentMethod $method = PaymentMethod::Cash, ?string $reference = null): Payment => Payment::receive($membership, Money::of($amount), $method, $reference, $this->bole, $this->today, $this->receptionist);
    $this->change = fn (Membership $membership, Plan $plan, Staff $by): Membership => PlanChange::make($membership, $plan, PriceChoice::full($plan->price), $by, $this->today);
    $this->balance = fn (Membership $membership): array => array_map(
        fn (Money $money): string => $money->toDecimal(),
        [Payment::balanceOf($membership->refresh())->amountPaid, Payment::balanceOf($membership)->balanceDue, Payment::balanceOf($membership)->leftToRefund],
    );
});

it('takes what was paid and not used off the new plan', function () {
    ($this->pay)($this->monthly, '2,500');

    $quote = PlanChange::quote($this->monthly, $this->threeMonths, PriceChoice::full($this->threeMonths->price), $this->today);
    $new = ($this->change)($this->monthly, $this->threeMonths, $this->receptionist);

    expect($quote->credit)->toEqual(Money::of('1,000'))
        ->and($quote->toPay)->toEqual(Money::of('5,500'))
        ->and($quote->endsOn->toDateString())->toBe($new->ends_on->toDateString())
        ->and(($this->balance)($this->monthly))->toBe(['1500.00', '0.00', '0.00'])
        ->and(($this->balance)($new))->toBe(['1000.00', '5500.00', '0.00'])
        ->and(Payment::balancesDueOf([$this->hana->id])[$this->hana->id])->toEqual(Money::of('5,500'));
});

it('leaves someone who paid less than they used owing only the part used', function (string $paid, array $old, array $new) {
    ($this->pay)($this->monthly, $paid);

    $changed = ($this->change)($this->monthly, $this->threeMonths, $this->receptionist);

    expect(($this->balance)($this->monthly))->toBe($old)
        ->and(($this->balance)($changed))->toBe($new);
})->with([
    'paid less than they used' => ['1,000', ['1000.00', '500.00', '0.00'], ['0.00', '6500.00', '0.00']],
    'paid a little more' => ['1,700', ['1500.00', '0.00', '0.00'], ['200.00', '6300.00', '0.00']],
]);

it('never counts the credit as money taken', function () {
    ($this->pay)($this->monthly, '2,500');
    $period = new ReportPeriod($this->gym, $this->today, $this->today);
    $figures = fn (): array => [
        json_encode(Payment::totalsOf(Payment::query())),
        json_encode((new DailyClosing($this->gym, $this->bole, $this->today))->figures()['taken']),
        json_encode(app(GymInsights::class)->revenue($this->gym, 1, null)),
        CashCount::expectedFor($this->receptionist, $this->bole)->format(),
        iterator_to_array((new TakingsByStaffReport($period))->rows(), false),
        iterator_to_array((new PaymentsReport($period))->rows(), false),
    ];
    $before = $figures();

    ($this->change)($this->monthly, $this->threeMonths, $this->receptionist);

    expect($figures())->toBe($before)
        ->and(Payment::query()->where('method', PaymentMethod::PlanChange)->count())->toBe(2)
        ->and(iterator_to_array((new PaymentsReport($period, PaymentMethod::PlanChange))->rows(), false))->toHaveCount(2)
        ->and(PaymentMethod::forTheDesk())->not->toContain(PaymentMethod::PlanChange);
});

it('leaves what the new plan doesn\'t cost to be refunded, by an owner or manager\'s change only', function () {
    $dayPass = ($this->plan)('Day pass', '300', 1);
    ($this->pay)($this->monthly, '2,500');

    expect(fn () => ($this->change)($this->monthly, $dayPass, $this->receptionist))
        ->toThrow(PaymentRefused::class, 'This change leaves 700.00 ETB to give back, so an owner or manager has to make it.')
        ->and($this->monthly->refresh()->changed_to_id)->toBeNull();

    $new = ($this->change)($this->monthly, $dayPass, $this->manager);

    expect(($this->balance)($this->monthly))->toBe(['2200.00', '0.00', '700.00'])
        ->and(($this->balance)($new))->toBe(['300.00', '0.00', '0.00'])
        ->and(Payment::refusalToRefund($this->monthly, Money::of('700.01'))?->getMessage())->toBe('Only 700.00 ETB is left to refund on this membership.');

    Payment::refund($this->monthly, Money::of('700'), PaymentMethod::Cash, null, $this->bole, $this->today, $this->manager);

    expect(($this->balance)($this->monthly))->toBe(['1500.00', '0.00', '0.00'])
        ->and(Payment::refusalToRefund($this->monthly, Money::of('1'))?->getMessage())->toBe('Nothing is left to refund on this membership.');
});

it('moves all the money on when a plan is changed again the same day', function () {
    ($this->pay)($this->monthly, '2,500');
    $wrong = ($this->change)($this->monthly, ($this->plan)('6 Months', '12,000', 180), $this->receptionist);
    ($this->pay)($wrong, '2,000');

    $right = ($this->change)($wrong, $this->threeMonths, $this->receptionist);

    expect(($this->balance)($wrong))->toBe(['0.00', '0.00', '0.00'])
        ->and(($this->balance)($right))->toBe(['3000.00', '3500.00', '0.00']);
});

it('ends an open payment link and parts agreed on the old plan', function () {
    $link = PaymentLink::factory()->create(['membership_id' => $this->monthly->id, 'amount' => Money::of('500')]);
    $agreement = PaymentAgreement::agree($this->monthly, [
        ['due_on' => $this->today, 'amount' => Money::of('1,000')],
        ['due_on' => $this->today->addDays(5), 'amount' => Money::of('1,500')],
    ], $this->manager);

    ($this->change)($this->monthly, $this->threeMonths, $this->receptionist);

    expect($link->refresh()->status)->toBe(PaymentLinkStatus::Cancelled)
        ->and($agreement->refresh()->end_reason)->toBe('Changed to 3 Months.')
        ->and($agreement->endedBy->is($this->receptionist))->toBeTrue();
});

it('is one line in the money log, flagged when the new plan costs less', function () {
    ($this->pay)($this->monthly, '2,500');
    $new = ($this->change)($this->monthly, $this->threeMonths, $this->receptionist);
    $cheaper = ($this->change)($new, ($this->plan)('Week', '900', 7), $this->manager);
    $lines = ActivityRecord::query()->where('action', ActivityAction::MembershipChanged)->orderBy('id')->get();

    expect($lines)->toHaveCount(2)
        ->and($lines[0]->flagged)->toBeFalse()
        ->and($lines[0]->branch_id)->toBe($this->bole->id)
        ->and(MoneyLogText::of($lines[0]))->toBe('Monthly changed to 3 Months at 6,500.00 ETB, until 16 Jun 2026 · 1,000.00 ETB unused, 1,000.00 ETB moved to the new plan')
        ->and($lines[1]->flagged)->toBeTrue()
        ->and(MoneyLogText::of($lines[1]))->toContain('100.00 ETB left to refund')
        ->and(ActivityRecord::query()->whereIn('action', [ActivityAction::PaymentReceived, ActivityAction::PaymentRefunded])->count())->toBe(1)
        ->and(($this->balance)($cheaper))->toBe(['900.00', '0.00', '0.00']);
});

it('can\'t have its moved money, or the payment it came from, voided', function () {
    $payment = ($this->pay)($this->monthly, '2,500');
    ($this->change)($this->monthly, $this->threeMonths, $this->receptionist);
    $moved = Payment::query()->where('method', PaymentMethod::PlanChange)->get();

    expect($moved->map(fn (Payment $entry): ?string => $entry->refusalToVoid()?->getMessage())->unique()->all())
        ->toBe(['This moved money to a new plan when the membership was changed, so it can\'t be voided on its own.'])
        ->and($moved->contains(fn (Payment $entry): bool => $entry->canTextReceipt()))->toBeFalse()
        ->and($payment->refresh()->refusalToVoid()?->getMessage())->toBe('Part of this payment moved to the plan the membership was changed to, so it can\'t be voided.');
});

it('changes nothing when the membership can\'t be changed', function () {
    $this->monthly->cancel($this->manager, 'Moved away.');

    expect(fn () => ($this->change)($this->monthly, $this->threeMonths, $this->manager))->toThrow(MembershipRefused::class)
        ->and(Membership::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(0);
});
