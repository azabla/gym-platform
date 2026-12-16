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
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    ExpenseCategory::startListFor($this->gym);
    $this->cleaning = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Cleaning)->sole();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->manager->assignToBranches($this->main);
    $this->hana = actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->url = fn (string $name, array $parameters = []) => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->expense = ['expense_category_id' => $this->cleaning->id, 'amount' => '150', 'branch_id' => $this->main->id];
});

it('records cash a receptionist paid from their drawer today, and refuses anything else', function () {
    $this->getJson(($this->url)('expense-categories.index'))->assertOk();

    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash'])
        ->assertCreated()
        ->assertJsonPath('data.from_drawer', true);

    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'telebirr', 'reference' => 'TB1'])
        ->assertUnprocessable()->assertJsonValidationErrors(['from_drawer']);
    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash', 'paid_on' => '2026-12-15'])
        ->assertUnprocessable()->assertJsonValidationErrors(['paid_on' => 'Receptionists record only what they paid today.']);
});

it('lists only the receptionist\'s own, voids one until it is counted, and never another\'s', function () {
    $managers = Expense::record($this->manager, $this->cleaning, Money::of('900'), CarbonImmutable::parse('2026-12-16'), PaymentMethod::Cash, $this->main, fromDrawer: true);
    $first = $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash'])->json('data.id');

    $this->getJson(($this->url)('expenses.index'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first);
    $this->postJson(($this->url)('expenses.void', ['expense' => $managers->id]), ['reason' => 'No.'])->assertForbidden();
    $this->postJson(($this->url)('expenses.void', ['expense' => $first]), ['reason' => 'Wrong amount.'])->assertOk();

    $second = $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash'])->json('data.id');
    CashCount::close($this->hana, $this->main, Money::zero(), 'Paid for water from an empty drawer.');

    $this->postJson(($this->url)('expenses.void', ['expense' => $second]), ['reason' => 'Too late.'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expense']);
});
