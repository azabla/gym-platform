<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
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

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 18:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->main->setCashFloat(Money::of('500'));
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->manager->assignToBranches($this->main);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    ExpenseCategory::startListFor($this->gym);
    $this->supplies = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Cleaning)->sole();
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]);
    $this->take = function (string $amount, Staff $by) use ($plan): Payment {
        $membership = Membership::sell(Member::factory()->for($this->main, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-12-15'), $by);

        return Payment::receive($membership, Money::of($amount), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-15'), $by);
    };
    $this->payOut = fn (string $amount, Staff $by, bool $fromDrawer = true, PaymentMethod $method = PaymentMethod::Cash): Expense => Expense::record($by, $this->supplies, Money::of($amount), CarbonImmutable::parse('2026-12-15'), $method, $this->main, fromDrawer: $fromDrawer);
});

it('expects the float plus the cash taken, less the cash paid out of the drawer', function () {
    ($this->take)('1,500', $this->manager);
    ($this->payOut)('200', $this->manager);
    ($this->payOut)('1,000', $this->owner, fromDrawer: false);

    $breakdown = CashCount::breakdownFor($this->manager, $this->main);

    expect($breakdown['float']->format())->toBe('500.00 ETB')
        ->and($breakdown['taken']->format())->toBe('1,500.00 ETB')
        ->and($breakdown['paid_out']->format())->toBe('200.00 ETB')
        ->and($breakdown['expected']->format())->toBe('1,800.00 ETB')
        ->and(CashCount::expectedFor($this->owner, $this->main)->format())->toBe('500.00 ETB', 'the owner\'s pocket expense is no one\'s drawer');
});

it('keeps the drawer expenses with the count once closed, and keeps its float if the branch\'s changes', function () {
    ($this->take)('1,500', $this->manager);
    $paidOut = ($this->payOut)('200', $this->manager);

    $count = CashCount::close($this->manager, $this->main, Money::of('1,800'), null);
    $this->main->setCashFloat(Money::of('1,000'));

    expect($paidOut->fresh()->cash_count_id)->toBe($count->id)
        ->and($count->fresh()->float()->format())->toBe('500.00 ETB')
        ->and($count->fresh()->paidOut()->format())->toBe('200.00 ETB')
        ->and($count->fresh()->difference()->isZero())->toBeTrue();

    $paidOut->void($this->owner, 'Recorded twice.');
    expect(CashCount::breakdownFor($this->manager, $this->main)['paid_out']->isZero())->toBeTrue('a counted expense voided later stays with its count');
});

it('drops a drawer expense voided before its count, and counts a drawer that only paid out', function () {
    ($this->payOut)('300', $this->manager)->void($this->owner, 'Wrong branch.');
    expect(CashCount::breakdownFor($this->manager, $this->main)['paid_out']->isZero())->toBeTrue();

    ($this->payOut)('100', $this->manager);
    $count = CashCount::close($this->manager, $this->main, Money::of('400'), null);

    expect($count->expected->format())->toBe('400.00 ETB');
});

it('refuses the drawer for anything but cash at a branch', function () {
    expect(fn () => ($this->payOut)('100', $this->manager, method: PaymentMethod::Telebirr))
        ->toThrow(ExpenseRefused::class, 'Only cash paid at a branch you work at comes from the drawer.');

    expect(fn () => Expense::record($this->owner, $this->supplies, Money::of('100'), CarbonImmutable::parse('2026-12-15'), PaymentMethod::Cash, null, fromDrawer: true))
        ->toThrow(ExpenseRefused::class);
});

it('reminds who has cash to count, less what they paid out', function () {
    ($this->take)('1,500', $this->manager);
    ($this->payOut)('200', $this->manager);

    expect(CashCount::waitingToBeCounted(null))->toEqual([['staff_id' => $this->manager->id, 'branch_id' => $this->main->id, 'amount' => Money::of('1,300')]]);
});
