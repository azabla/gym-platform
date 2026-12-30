<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\MyPay;
use App\Filament\Staff\Pages\StaffPayMonth;
use App\Filament\Staff\PanelUser;
use App\Reports\StaffPayReport;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Allowances and deductions that repeat, on the page of someone's pay
 * (ADR 0086).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    Branch::factory()->for($this->gym)->create();
    $this->owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->november = CarbonImmutable::parse('2026-11-01');
    PayTerms::setFor($this->hana, PayBasis::Monthly, Money::of('8,000'), $this->november, false, false, $this->owner);

    $this->page = fn (?Staff $staff = null, string $month = '2026-11'): Testable => Livewire::withQueryParams(['person' => ($staff ?? $this->hana)->id, 'month' => $month])->test(StaffPayMonth::class);
    $this->action = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('repeating');
    $this->net = fn (string $month = '2026-11'): string => app(PaySheets::class)->for($this->hana, CarbonImmutable::parse("{$month}-01"), CarbonImmutable::now())->net()->toDecimal();
    $this->start = fn (string $name = 'Transport', string $amount = '1,000', string $untaxed = '0', ?Staff $staff = null): RepeatingAmount => RepeatingAmount::start($staff ?? $this->hana, PayLineKind::Allowance, $name, Money::of($amount), Money::of($untaxed), $this->november, null, $this->owner);
});

it('starts an allowance and a deduction, which show and count at once', function () {
    ($this->page)()
        ->assertSee('None yet: a transport allowance')
        ->callAction(($this->action)('startRepeating'), ['kind' => 'allowance', 'name' => 'Transport', 'amount' => '1,000', 'first_month' => '2026-11-01'])
        ->assertHasNoFormErrors()
        ->callAction(($this->action)('startRepeating'), ['kind' => 'repeating_deduction', 'name' => 'Savings group', 'amount' => '300', 'first_month' => '2026-11-01', 'last_month' => '2027-02-01'])
        ->assertHasNoFormErrors()
        ->assertSee(['Transport: +1,000.00 ETB, from Nov 2026', 'Savings group: −300.00 ETB, from Nov 2026 to Feb 2027', 'Every month', 'Savings group']);

    expect(($this->net)())->toBe('8700.00')->and(($this->net)('2027-03'))->toBe('9000.00');
});

it('asks how much of an allowance is untaxed, when the gym takes income tax', function (string $taxed, ?string $untaxed, string $kept) {
    PaySettings::of($this->gym)->set(true, false, 150);
    ($this->page)()
        ->callAction(($this->action)('startRepeating'), ['kind' => 'allowance', 'name' => 'Transport', 'amount' => '1,000', 'taxed' => $taxed, 'untaxed' => $untaxed, 'first_month' => '2026-11-01'])
        ->assertHasNoFormErrors();

    expect(RepeatingAmount::query()->sole()->untaxed->toDecimal())->toBe($kept);
})->with([
    'all of it taxed' => ['all', null, '0.00'],
    'a part of it' => ['part', '600', '600.00'],
    'none of it' => ['none', null, '1000.00'],
]);

it('changes one from a month on, and stops it', function () {
    $transport = ($this->start)();
    MonthPay::approve($this->hana, $this->november, Money::of('9,000'), false, $this->owner);

    $page = ($this->page)()
        ->mountAction(($this->action)('changeRepeating'))
        ->assertSchemaStateSet(['repeating_id' => $transport->id, 'amount' => '1000.00', 'from' => '2026-12-01'])
        ->fillForm(['amount' => '1,200'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertSee(['Transport: +1,000.00 ETB, from Nov 2026 to Nov 2026', 'Transport: +1,200.00 ETB, from Dec 2026']);
    expect(($this->net)('2026-12'))->toBe('9200.00')->and(($this->net)())->toBe('9000.00');

    $changed = RepeatingAmount::query()->whereNull('last_month')->sole();
    $page->callAction(($this->action)('stopRepeating'), ['repeating_id' => $changed->id, 'last_month' => '2026-12-01'])->assertHasNoFormErrors();
    expect(($this->net)('2027-01'))->toBe('8000.00');

    $page->callAction(($this->action)('stopRepeating'), ['repeating_id' => $changed->id, 'last_month' => 'carries_on'])->assertHasNoFormErrors();
    expect(($this->net)('2027-01'))->toBe('9200.00');

    $page->callAction(($this->action)('stopRepeating'), ['repeating_id' => $changed->id, 'last_month' => 'taken_away'])->assertHasNoFormErrors();
    expect(RepeatingAmount::query()->pluck('id')->all())->toBe([$transport->id]);

    // The one an approved month has can't be taken away.
    $page->callAction(($this->action)('stopRepeating'), ['repeating_id' => $transport->id, 'last_month' => 'taken_away'])->assertHasFormErrors(['last_month']);
});

it('leaves one out of a month, and counts it again', function () {
    $transport = ($this->start)();
    $phone = ($this->start)('Phone', '200');

    $page = ($this->page)()->callTableAction('leaveOutRepeating', "allowance-{$transport->id}");
    expect(($this->net)())->toBe('8200.00')->and(($this->net)('2026-12'))->toBe('9200.00');

    $page->assertSee('Left out')
        ->assertTableActionHidden('putBackRepeating', "allowance-{$phone->id}")
        ->callTableAction('putBackRepeating', "allowance-{$transport->id}");
    expect(($this->net)())->toBe('9200.00');
});

it('names it on the payslip and adds it up in the CSV file', function () {
    ($this->start)('Transport', '1,000', '600');
    ($this->start)('Phone', '200');
    $pay = MonthPay::approve($this->hana, $this->november, Money::of('9,200'), false, $this->owner);

    $this->get(MyPay::payslipOf($pay))->assertOk()->assertSee(['Transport', '600.00 ETB untaxed', 'Phone'])->assertDontSee('Allowance');
    $report = new StaffPayReport($this->gym, $this->november, $this->owner);
    $row = array_combine($report->headings(), iterator_to_array($report->rows(), false)[0]);
    expect($row['Allowances'])->toBe('1200.00')->and($row['Repeating deductions'])->toBe('0.00')->and($row['To pay'])->toBe('9200.00');
});

it('lets only those who set someone\'s pay change it', function () {
    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant, 'works_at_all_branches' => true]);
    PayTerms::setFor($accountant, PayBasis::Monthly, Money::of('9,000'), $this->november, false, false, $this->owner);
    $theirs = ($this->start)(staff: $accountant);
    app(CurrentStaff::class)->set($accountant);
    $this->actingAs(PanelUser::query()->findOrFail($accountant->user_id), 'staff_panel');

    ($this->page)($accountant)
        ->assertSee('Transport: +1,000.00 ETB')
        ->assertDontSeeHtml(['startRepeating', 'changeRepeating', 'stopRepeating'])
        ->assertTableActionHidden('leaveOutRepeating', "allowance-{$theirs->id}");

    ($this->page)()->assertSeeHtml('startRepeating');
});
