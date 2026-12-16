<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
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
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->cleaning = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Cleaning)->sole();
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->main->setCashFloat(Money::of('500'));
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->assignToBranches($this->main);
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->manager->assignToBranches($this->main);
    $this->today = CarbonImmutable::parse('2026-12-16');
    $this->pay = fn (Staff $by, array $overrides = []): Expense => Expense::record(
        $by,
        $this->cleaning,
        Money::of('150'),
        $overrides['paid_on'] ?? $this->today,
        $overrides['method'] ?? PaymentMethod::Cash,
        array_key_exists('branch', $overrides) ? ($overrides['branch'] === 'bole' ? $this->bole : $overrides['branch']) : $this->main,
        'Water delivery',
        fromDrawer: $overrides['from_drawer'] ?? true,
    );
});

it('lets a receptionist pay from their own drawer, which their count then takes off', function () {
    ($this->pay)($this->hana);

    expect(CashCount::breakdownFor($this->hana, $this->main)['paid_out']->format())->toBe('150.00 ETB')
        ->and(CashCount::expectedFor($this->hana, $this->main)->format())->toBe('350.00 ETB');
});

it('refuses a receptionist anything but cash from their drawer at their branch today', function (array $overrides, string $field) {
    try {
        ($this->pay)($this->hana, $overrides);
    } catch (ExpenseRefused $refused) {
        expect($refused->field)->toBe($field);

        return;
    }

    $this->fail('It was recorded.');
})->with([
    'not from the drawer' => [['from_drawer' => false], 'from_drawer'],
    'a transfer' => [['method' => PaymentMethod::BankTransfer, 'from_drawer' => false], 'from_drawer'],
    'yesterday' => [['paid_on' => CarbonImmutable::parse('2026-12-15')], 'paid_on'],
    'the whole gym' => [['branch' => null, 'from_drawer' => false], 'branch_id'],
    'another branch' => [['branch' => 'bole'], 'branch_id'],
]);

it('shows a receptionist only the drawer expenses they recorded', function () {
    $hanas = ($this->pay)($this->hana);
    ($this->pay)($this->manager);
    ($this->pay)($this->manager, ['from_drawer' => false]);

    expect(Expense::query()->seenBy($this->hana)->pluck('id')->all())->toBe([$hanas->id])
        ->and(Expense::query()->seenBy($this->manager)->count())->toBe(3);
});

it('lets a receptionist void theirs until it is counted, and managers after', function () {
    ($this->pay)($this->hana)->void($this->hana, 'Wrong amount.');
    $counted = ($this->pay)($this->hana);
    CashCount::close($this->hana, $this->main, Money::of('350'), null);

    expect(fn () => $counted->fresh()->void($this->hana, 'Changed my mind.'))->toThrow(ExpenseRefused::class, 'This expense is in a closed cash count.');

    $counted->fresh()->void($this->manager, 'Recorded twice.');
    expect($counted->fresh()->voided_at)->not->toBeNull();
});
