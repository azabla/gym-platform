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
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    ExpenseCategory::startListFor($this->gym);
    $this->cleaning = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Cleaning)->sole();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->main->setCashFloat(Money::of('500'));
    $this->manager = actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]);
    $membership = Membership::sell(Member::factory()->for($this->main, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-12-15'), $this->manager);
    Payment::receive($membership, Money::of('1,500'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-15'), $this->manager);
    $this->url = fn (string $name, array $parameters = []) => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->expense = ['expense_category_id' => $this->cleaning->id, 'amount' => '200', 'branch_id' => $this->main->id];
});

it('pays cash at a branch from the drawer unless told not to', function () {
    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash'])
        ->assertCreated()
        ->assertJsonPath('data.from_drawer', true);
    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash', 'from_drawer' => false])
        ->assertCreated()
        ->assertJsonPath('data.from_drawer', false);
    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'telebirr', 'reference' => 'TB1'])
        ->assertCreated()
        ->assertJsonPath('data.from_drawer', false);

    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'telebirr', 'reference' => 'TB2', 'from_drawer' => true])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['from_drawer' => 'Only cash paid at a branch you work at comes from the drawer.']);

    expect(Expense::query()->where('from_drawer', true)->count())->toBe(1);
});

it('explains what each drawer should hold, and keeps the float and paid out on a closed count', function () {
    $this->postJson(($this->url)('expenses.store'), [...$this->expense, 'method' => 'cash'])->assertCreated();

    $this->getJson(($this->url)('cash-counts.expected'))
        ->assertOk()
        ->assertJsonPath('data.0.branch.name', 'Main')
        ->assertJsonPath('data.0.expected.amount_minor', 180000)
        ->assertJsonPath('data.0.float.amount_minor', 50000)
        ->assertJsonPath('data.0.taken.amount_minor', 150000)
        ->assertJsonPath('data.0.paid_out.amount_minor', 20000);

    $this->postJson(($this->url)('cash-counts.store'), ['branch_id' => $this->main->id, 'counted' => '1,800'])
        ->assertCreated()
        ->assertJsonPath('data.difference.amount_minor', 0)
        ->assertJsonPath('data.float.amount_minor', 50000)
        ->assertJsonPath('data.paid_out.amount_minor', 20000);

    expect(CashCount::query()->sole()->paidOut()->format())->toBe('200.00 ETB');
});
