<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Models\AuthorityPayment;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\MyPay;
use App\Filament\Staff\Pages\StaffPay;
use App\Filament\Staff\Pages\StaffPayMonth;
use App\Filament\Staff\PanelUser;
use App\Reports\StaffPayReport;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Paying staff in the panel (ADR 0080): marking months paid, advances, tax
 * and pension paid over, each person's own pay and the payslip.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    [$this->hana, $this->dawit] = Staff::factory()->for($this->gym)->count(2)->create(['role' => StaffRole::Receptionist])->all();
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->dawit->user->update(['name' => 'Dawit Bekele']);
    $this->november = CarbonImmutable::parse('2026-11-01');

    $this->pays = fn (Staff $staff, string $salary): PayTerms => PayTerms::setFor($staff, PayBasis::Monthly, Money::of($salary), $this->november, true, true, $this->owner);
    $this->approve = fn (Staff $staff): MonthPay => MonthPay::approve($staff, $this->november, app(PaySheets::class)->for($staff, $this->november, CarbonImmutable::now())->net(), true, $this->owner);
    $this->paid = function (Staff $staff): MonthPay {
        $pay = ($this->approve)($staff);
        $pay->markPaid(PaidHow::of($this->gym, CarbonImmutable::parse('2026-12-01'), PaymentMethod::BankTransfer, 'FT26335XYZ'), $this->owner);

        return $pay;
    };
    $this->signIn = function (Staff $staff): void {
        app(CurrentStaff::class)->set($staff);
        $this->actingAs(PanelUser::query()->findOrFail($staff->user_id), 'staff_panel');
    };
    $this->list = fn (): Testable => Livewire::test(StaffPay::class)->filterTable('month', '2026-11');
    $this->page = fn (?Staff $staff = null): Testable => Livewire::withQueryParams(['person' => ($staff ?? $this->hana)->id, 'month' => '2026-11'])->test(StaffPayMonth::class);
});

it('marks one person paid, and undoes it', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->list)()->assertTableActionHidden('markPaid', $this->hana);
    $pay = ($this->approve)($this->hana);

    ($this->list)()
        ->callTableAction('markPaid', $this->hana, ['method' => 'bank_transfer', 'paid_on' => '2026-12-01', 'reference' => 'FT26335XYZ'])
        ->assertNotified('Marked paid: 8,000.00 ETB to Hana Girma.')
        ->assertTableColumnStateSet('status', MonthPayStatus::Paid, $this->hana)
        ->assertTableActionHidden('markPaid', $this->hana);
    expect(Expense::query()->counted()->sole()->reference)->toBe('FT26335XYZ');

    ($this->page)()
        ->assertSee('On 1 Dec 2026, Bank transfer')
        ->assertActionHidden('sendBack')
        ->callAction('undoPayment', ['reason' => 'The transfer failed'])
        ->assertActionVisible('markPaid');
    expect(Expense::query()->counted()->exists())->toBeFalse()
        ->and($pay->refresh()->status())->toBe(MonthPayStatus::Approved);
});

it('marks several people paid at once, and says who it could not', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->pays)($this->dawit, '6,000');
    ($this->approve)($this->hana);

    ($this->list)()
        ->callTableBulkAction('markSelectedPaid', [$this->hana, $this->dawit], ['method' => 'cash', 'paid_on' => '2026-12-02'])
        ->assertNotified('1 person marked paid.');

    expect(Expense::query()->sole()->amount->toDecimal())->toBe('8000.00');
});

it('gives an advance, shows what is left of it, and cancels one', function () {
    ($this->pays)($this->hana, '8,000');

    ($this->page)()
        ->callAction('giveAdvance', ['amount' => '3,000', 'months' => 3, 'method' => 'cash', 'paid_on' => '2026-11-20', 'note' => 'School fees'])
        ->assertNotified('Advance of 3,000.00 ETB given to Hana Girma.')
        ->assertSee(['3,000.00 ETB on 20 Nov 2026, taken back over 3 months (School fees)', 'Advance taken back', '3,000.00 ETB was left to take back']);

    $advance = SalaryAdvance::query()->sole();
    ($this->page)()->callAction(TestAction::make('cancelAdvance')->schemaComponent('advances', schema: 'content'), ['advance_id' => $advance->id, 'reason' => 'Never handed over'])
        ->assertDontSee('School fees');
    expect($advance->refresh()->cancelled_at)->not->toBeNull();

    // Accountants see advances but don't give them.
    ($this->signIn)(Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant, 'works_at_all_branches' => true]));
    ($this->page)()->assertActionHidden('giveAdvance');
});

it('shows each person only their own paid months, with a payslip', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->pays)($this->dawit, '6,000');
    $hanas = ($this->paid)($this->hana);
    $dawits = ($this->approve)($this->dawit);

    ($this->signIn)($this->hana);
    Livewire::test(MyPay::class)
        ->assertCanSeeTableRecords([$hanas])
        ->assertCanNotSeeTableRecords([$dawits])
        ->assertTableColumnFormattedStateSet('net', '8,000.00 ETB', $hanas);
    Livewire::test(StaffPay::class)->assertForbidden();

    $this->get(MyPay::payslipOf($hanas))->assertOk()->assertSee(['Hana Girma', 'Nov 2026', '8,000.00 ETB', 'FT26335XYZ']);
    $this->get(MyPay::payslipOf($dawits))->assertNotFound();

    // Dawit's isn't paid yet, so it isn't his to see.
    ($this->signIn)($this->dawit);
    Livewire::test(MyPay::class)->assertCanNotSeeTableRecords([$hanas, $dawits]);
    $this->get(MyPay::payslipOf($dawits))->assertNotFound();

    ($this->signIn)(Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager, 'works_at_all_branches' => true]));
    $this->get(MyPay::payslipOf($hanas))->assertNotFound();
    expect(MyPay::shouldRegisterNavigation())->toBeFalse();

    ($this->signIn)($this->owner);
    $this->get(MyPay::payslipOf($dawits))->assertOk()->assertSee('To pay');
});

it('records the month\'s tax and pension as paid over, and undoes it', function () {
    PaySettings::of($this->gym)->set(true, true, 150);
    ($this->pays)($this->hana, '10,000');
    ($this->list)()->assertDontSee('Income tax and pension');
    ($this->approve)($this->hana);

    $list = ($this->list)()->assertSee(['Still to pay over: 1,650.00 ETB', 'Still to pay over: 1,800.00 ETB']);
    $in = fn (string $action): TestAction => TestAction::make($action)->schemaComponent('authorities', schema: 'content');
    $list->callAction($in('pay_income_tax'), ['method' => 'cash', 'paid_on' => '2026-12-02'])
        ->assertNotified('Recorded as paid over.')
        ->assertDontSee('Still to pay over: 1,650.00 ETB')
        ->assertSee('Still to pay over: 1,800.00 ETB')
        ->assertDontSee('Record tax as paid')
        ->callAction($in('undoPayOver'), ['payment_id' => AuthorityPayment::query()->sole()->id, 'reason' => 'Wrong month'])
        ->assertSee('Still to pay over: 1,650.00 ETB')
        ->assertSee('Record tax as paid');
    expect(Expense::query()->counted()->exists())->toBeFalse();
});

it('writes the month as a CSV file, one person a line', function () {
    PaySettings::of($this->gym)->set(true, true, 150);
    ($this->pays)($this->hana, '10,000');
    ($this->pays)($this->dawit, '6,000');
    ($this->paid)($this->hana);

    $report = new StaffPayReport($this->gym, $this->november, $this->owner);
    $rows = array_map(fn (array $row): array => array_combine($report->headings(), $row), iterator_to_array($report->rows(), false));

    expect($report->filename())->toEndWith('-staff-pay-2026-11.csv')
        ->and(array_column($rows, 'Staff member'))->toBe(['Dawit Bekele', 'Hana Girma'])
        ->and(array_intersect_key($rows[1], array_flip(['Salary', 'Income tax', 'Pension', 'To pay', 'Gym\'s pension', 'Status', 'Paid on', 'Reference'])))->toBe([
            'Salary' => '10000.00', 'Income tax' => '-1650.00', 'Pension' => '-700.00', 'To pay' => '7650.00', 'Gym\'s pension' => '1100.00', 'Status' => 'paid', 'Paid on' => '2026-12-01', 'Reference' => 'FT26335XYZ',
        ]);
    ($this->list)()->callAction('download')->assertFileDownloaded($report->filename());
});
