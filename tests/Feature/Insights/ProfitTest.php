<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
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
use App\Filament\Staff\Pages\Reports;
use App\Filament\Staff\Widgets\MoneyOverview;
use App\Insights\GymInsights;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]);
    $rent = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Rent)->sole();
    $salaries = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Salaries)->sole();

    // November: 3,000 taken at Main, 2,000 at Bole; rent 4,000 for the whole gym, a 500 salary at Bole, a voided 900.
    foreach ([[$this->main, '3,000'], [$this->bole, '2,000']] as [$branch, $amount]) {
        $membership = Membership::sell(Member::factory()->for($branch, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-11-01'), $this->owner);
        Payment::receive($membership, Money::of($amount), PaymentMethod::Cash, null, $branch, CarbonImmutable::parse('2026-11-05'), $this->owner);
    }

    Expense::record($this->owner, $rent, Money::of('4,000'), CarbonImmutable::parse('2026-11-01'), PaymentMethod::BankTransfer, null);
    Expense::record($this->owner, $salaries, Money::of('500'), CarbonImmutable::parse('2026-11-10'), PaymentMethod::Cash, $this->bole);
    Expense::record($this->owner, $salaries, Money::of('900'), CarbonImmutable::parse('2026-11-10'), PaymentMethod::Cash, $this->bole)->void($this->owner, 'Twice.');
});

it('gives money taken, spent and profit each month, with spending by category', function () {
    $november = collect(app(GymInsights::class)->profit($this->gym, 3, null, andTheWholeGym: true))->last();

    expect($november['taken']->toDecimal())->toBe('5000.00')
        ->and($november['spent']->toDecimal())->toBe('4500.00')
        ->and($november['profit']->toDecimal())->toBe('500.00')
        ->and($november['by_category'])->toHaveKeys(['Rent', 'Salaries']);
});

it('leaves the whole gym\'s expenses out of a branch\'s profit', function () {
    $november = collect(app(GymInsights::class)->profit($this->gym, 3, [$this->bole->id], andTheWholeGym: false))->last();

    expect($november['taken']->toDecimal())->toBe('2000.00')
        ->and($november['spent']->toDecimal())->toBe('500.00')
        ->and($november['profit']->toDecimal())->toBe('1500.00');
});

it('shows owners spent and profit on the dashboard, and receptionists neither', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(MoneyOverview::class, ['pageFilters' => ['from' => '2026-11-01', 'to' => '2026-11-28']])
        ->assertSee(['Spent', '4,500.00 ETB', 'Profit', '500.00 ETB']);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);

    Livewire::test(MoneyOverview::class, ['pageFilters' => ['from' => '2026-11-01', 'to' => '2026-11-28']])
        ->assertSee(['500.00 ETB', 'At the branch, without whole-gym expenses']);
});

it('gives the profit insight and the expenses report in the staff API and the panel, to those who see expenses', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->getJson('/api/v1/organizations/demo-gym/insights/profit?months=3')
        ->assertOk()
        ->assertJsonPath('data.whole_gym_expenses', true)
        ->assertJsonPath('data.months.2.profit.amount_minor', 50000);

    $csv = $this->get('/api/v1/organizations/demo-gym/reports/insights/profit?months=3')->assertOk()->streamedContent();

    expect($csv)->toContain('Month,Taken,Spent,Profit,Rent,Salaries')->toContain('2026-11,5000.00,4500.00,500.00,4000.00,500.00');

    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson('/api/v1/organizations/demo-gym/insights/profit')->assertForbidden();

    actingAsStaffInPanel($this->gym, StaffRole::Accountant);

    Livewire::test(Reports::class)
        ->callAction(TestAction::make('downloadExpenses')->schemaComponent('downloadExpenses', 'content'), ['from' => '2026-11-01', 'to' => '2026-11-28'])
        ->assertFileDownloaded();
});
