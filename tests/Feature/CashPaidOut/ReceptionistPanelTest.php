<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Staff\Resources\Expenses\Pages\ViewExpense;
use App\Filament\Staff\Resources\RepeatingExpenses\Pages\ListRepeatingExpenses;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    ExpenseCategory::startListFor($this->gym);
    $this->cleaning = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Cleaning)->sole();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->manager->assignToBranches($this->main);
    $this->hana = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
});

it('records cash a receptionist paid today from their own drawer, whatever the hidden fields held', function () {
    Livewire::test(ListExpenses::class)
        ->assertActionVisible('record')
        ->callAction('record', ['expense_category_id' => $this->cleaning->id, 'amount' => '150', 'branch' => (string) $this->main->id, 'payee' => 'Water delivery', 'method' => 'bank_transfer', 'paid_on' => '2026-12-01'])
        ->assertHasNoFormErrors()
        ->assertNotified('Expense recorded.');

    $expense = Expense::query()->sole();
    expect($expense->from_drawer)->toBeTrue()
        ->and($expense->method)->toBe(PaymentMethod::Cash)
        ->and($expense->paid_on->toDateString())->toBe('2026-12-16')
        ->and(CashCount::breakdownFor($this->hana, $this->main)['paid_out']->format())->toBe('150.00 ETB');
});

it('lists only the receptionist\'s own drawer expenses, and lets them void one not yet counted', function () {
    $hanas = Expense::record($this->hana, $this->cleaning, Money::of('150'), CarbonImmutable::parse('2026-12-16'), PaymentMethod::Cash, $this->main, fromDrawer: true);
    $managers = Expense::record($this->manager, $this->cleaning, Money::of('900'), CarbonImmutable::parse('2026-12-16'), PaymentMethod::Cash, $this->main, fromDrawer: true);

    Livewire::test(ListExpenses::class)
        ->assertCanSeeTableRecords([$hanas])
        ->assertCanNotSeeTableRecords([$managers]);

    Livewire::test(ViewExpense::class, ['record' => $hanas->getRouteKey()])
        ->callAction('void', ['reason' => 'Wrong amount.']);

    expect($hanas->fresh()->voided_at)->not->toBeNull();
});

it('keeps repeating expenses from receptionists', function () {
    Livewire::test(ListRepeatingExpenses::class)->assertForbidden();
});
