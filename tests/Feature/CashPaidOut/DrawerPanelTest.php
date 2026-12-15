<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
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
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\CashCounts\Pages\ListCashCounts;
use App\Filament\Staff\Resources\Expenses\Pages\ListExpenses;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    ExpenseCategory::startListFor($this->gym);
    $this->cleaning = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Cleaning)->sole();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->main->setCashFloat(Money::of('500'));
    $this->manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]);
    $membership = Membership::sell(Member::factory()->for($this->main, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-12-15'), $this->manager);
    Payment::receive($membership, Money::of('1,500'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-15'), $this->manager);
});

it('records a cash expense paid from the drawer, which the count then takes off', function () {
    Livewire::test(ListExpenses::class)
        ->mountAction('record')
        ->fillForm(['expense_category_id' => $this->cleaning->id, 'amount' => '200', 'branch' => (string) $this->main->id, 'method' => 'cash', 'from_drawer' => true])
        ->callMountedAction()
        ->assertNotified('Expense recorded.');

    expect(Expense::query()->sole()->from_drawer)->toBeTrue()
        ->and(CashCount::expectedFor($this->manager, $this->main)->format())->toBe('1,800.00 ETB');
});

it('doesn\'t take a transfer off the drawer even with the toggle left on', function () {
    Livewire::test(ListExpenses::class)
        ->callAction('record', ['expense_category_id' => $this->cleaning->id, 'amount' => '200', 'branch' => (string) $this->main->id, 'paid_on' => '2026-12-15', 'method' => 'telebirr', 'reference' => 'TB1', 'from_drawer' => true])
        ->assertNotified('Expense recorded.');

    expect(Expense::query()->sole()->from_drawer)->toBeFalse();
});

it('closes cash exactly when the float and what was paid out are counted in', function () {
    Expense::record($this->manager, $this->cleaning, Money::of('200'), CarbonImmutable::parse('2026-12-15'), PaymentMethod::Cash, $this->main, fromDrawer: true);

    Livewire::test(ListCashCounts::class)
        ->mountAction('close')
        ->fillForm(['branch_id' => $this->main->id, 'counted' => '1,800'])
        ->callMountedAction()
        ->assertNotified('Cash closed.');

    expect(CashCount::query()->sole()->difference()->isZero())->toBeTrue();
});
