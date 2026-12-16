<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Expenses\ExpenseResource;
use App\Filament\Staff\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Staff\Resources\Expenses\Pages\ViewExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->rent = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Rent)->sole();
});

it('lets an owner record an expense for the whole gym with its receipt, and see the totals', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListExpenses::class)
        ->callAction('record', [
            'expense_category_id' => $this->rent->id,
            'amount' => '15,000',
            'branch' => 'gym',
            'paid_on' => '2026-11-28',
            'method' => PaymentMethod::BankTransfer->value,
            'payee' => 'Ato Kebede',
            'receipt' => UploadedFile::fake()->image('receipt.jpg', 600, 900),
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Expense recorded.');

    $expense = Expense::query()->sole();

    expect($expense->branch_id)->toBeNull()
        ->and($expense->receipt_path)->not->toBeNull();

    Livewire::test(ListExpenses::class)
        ->assertSee(['Spent 15,000.00 ETB in 1 expense', 'Rent', 'The whole gym', 'Ato Kebede']);
});

it('voids an expense from its page, with a reason', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $expense = Expense::record($owner, $this->rent, Money::of('500'), CarbonImmutable::parse('2026-11-28'), PaymentMethod::Cash, $this->main);

    Livewire::test(ViewExpense::class, ['record' => $expense->getRouteKey()])
        ->assertSee(['500.00 ETB', 'History'])
        ->callAction('void', ['reason' => 'Recorded twice.'])
        ->assertNotified('Expense voided.');

    expect($expense->refresh()->voided_at)->not->toBeNull();
});

it('shows a manager only their branches\' expenses and lets them record only there', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $atMain = Expense::record($owner, $this->rent, Money::of('500'), CarbonImmutable::parse('2026-11-28'), PaymentMethod::Cash, $this->main);
    $atBole = Expense::record($owner, $this->rent, Money::of('700'), CarbonImmutable::parse('2026-11-28'), PaymentMethod::Cash, $this->bole);
    $wholeGym = Expense::record($owner, $this->rent, Money::of('15,000'), CarbonImmutable::parse('2026-11-28'), PaymentMethod::Cash, null);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);

    Livewire::test(ListExpenses::class)
        ->assertCanSeeTableRecords([$atBole])
        ->assertCanNotSeeTableRecords([$atMain, $wholeGym])
        ->callAction('record', ['expense_category_id' => $this->rent->id, 'amount' => '100', 'branch' => 'gym', 'paid_on' => '2026-11-28', 'method' => 'cash'])
        ->assertHasActionErrors(['branch']);
});

it('keeps expenses from trainers; receptionists see only their own drawer (ADR 0068)', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    $this->get(ExpenseResource::getUrl('index', tenant: $this->gym))->assertForbidden();

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    $this->get(ExpenseResource::getUrl('index', tenant: $this->gym))->assertOk();
});
