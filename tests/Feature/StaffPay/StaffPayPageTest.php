<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\MonthPayLine;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Shared\Money\Money;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Pages\StaffPay;
use App\Filament\Staff\Pages\StaffPayMonth;
use App\Filament\Staff\PanelUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Preparing and approving pay in the staff panel (ADR 0080). Hana has 16
 * hours on the rota in November, so with a salary of 8,000 birr a missed
 * shift is worth 4,000 and half an hour 250.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant, 'works_at_all_branches' => true]);
    [$this->hana, $this->dawit] = Staff::factory()->for($this->gym)->count(2)->create(['role' => StaffRole::Receptionist])->all();
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->dawit->user->update(['name' => 'Dawit Bekele']);
    $this->november = CarbonImmutable::parse('2026-11-01');

    $this->pays = fn (Staff $staff, string $salary): PayTerms => PayTerms::setFor($staff, PayBasis::Monthly, Money::of($salary), $this->november, false, false, $this->owner);
    // Of two shifts in November Hana missed one and was half an hour late for the other.
    $this->missedAndLate = function (): void {
        ClockInScreen::setUp($this->main, 'Tablet', $this->owner)[0]->forceFill(['created_at' => '2026-10-01'])->save();
        foreach (['2026-11-03', '2026-11-04'] as $day) {
            Shift::factory()->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'day' => $day, 'starts_at' => "{$day} 05:00", 'ends_at' => "{$day} 13:00"]);
        }
        ClockIn::factory()->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'clocked_in_at' => '2026-11-04 05:30', 'clocked_out_at' => '2026-11-04 13:00']);
    };
    $this->sheet = fn (?Staff $staff = null): ?PaySheet => app(PaySheets::class)->for(($staff ?? $this->hana)->refresh(), $this->november, CarbonImmutable::now());
    $this->signIn = function (Staff $staff): void {
        app(CurrentStaff::class)->set($staff);
        $this->actingAs(PanelUser::query()->findOrFail($staff->user_id), 'staff_panel');
    };
    $this->list = fn (): Testable => Livewire::test(StaffPay::class)->filterTable('month', '2026-11');
    $this->page = fn (?Staff $staff = null): Testable => Livewire::withQueryParams(['person' => ($staff ?? $this->hana)->id, 'month' => '2026-11'])->test(StaffPayMonth::class);
});

it('shows what everyone comes to in the month, and whose pay is not set', function () {
    ($this->pays)($this->hana, '8,000');
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('500'), 'Lost key', false, $this->owner);
    ($this->pays)($this->dawit, '6,000');
    MonthPay::approve($this->dawit, $this->november, Money::of('6,000'), false, $this->owner);

    ($this->list)()
        ->assertCanSeeTableRecords([$this->hana, $this->dawit, $this->accountant, $this->owner])
        ->assertTableColumnFormattedStateSet('net', '7,500.00 ETB', $this->hana)
        ->assertTableColumnStateSet('pay', 'Not set', $this->accountant)
        ->assertTableColumnStateSet('status', MonthPayStatus::Approved, $this->dawit)
        ->assertSeeInOrder(['14,000.00 ETB', '500.00 ETB', '13,500.00 ETB', '1 of 2'])
        ->filterTable('status', 'not_set')
        ->assertCanSeeTableRecords([$this->accountant, $this->owner])
        ->assertCanNotSeeTableRecords([$this->hana, $this->dawit])
        ->filterTable('status', 'approved')
        ->assertCanSeeTableRecords([$this->dawit])
        ->assertCanNotSeeTableRecords([$this->hana, $this->owner]);
});

it('sets what someone is paid, from any day the first time and from the first of a month after', function () {
    ($this->list)()
        ->callTableAction('setPay', $this->hana, ['basis' => 'hourly', 'amount' => '60', 'starts_on' => '2026-11-16'])
        ->assertNotified('Pay set for Hana Girma.')
        ->assertTableColumnStateSet('pay', '60.00 ETB an hour', $this->hana)
        ->callTableAction('setPay', $this->hana, ['basis' => 'monthly', 'amount' => '9,000', 'starts_on' => '2026-12-01'])
        ->assertTableColumnStateSet('pay', '60.00 ETB an hour', $this->hana)
        ->filterTable('month', '2026-12')
        ->assertTableColumnStateSet('pay', '9,000.00 ETB a month', $this->hana)
        ->mountTableAction('setPay', $this->hana)
        ->assertMountedActionModalSee('Now: 9,000.00 ETB a month.');

    expect(PayTerms::query()->where('staff_id', $this->hana->id)->orderBy('month')->pluck('starts_on')->map->toDateString()->all())->toBe(['2026-11-16', '2026-12-01']);
});

it('counts, changes or leaves out what is suggested, and adds amounts by hand', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->missedAndLate)();
    $net = fn (): string => ($this->sheet)()->net()->toDecimal();

    $page = ($this->page)()
        ->assertSee(['1 shift, 8 h', 'Once, 30 min', '2 suggestions aren', '4,000.00 ETB'])
        ->callTableAction('change', 'missed', ['amount' => '3,000', 'note' => 'She called that morning']);
    expect($net())->toBe('5000.00');

    $page->callTableAction('accept', 'late')->assertTableActionHidden('accept', 'late');
    expect($net())->toBe('4750.00');

    $page->callTableAction('leaveOut', 'late')
        ->assertDontSee('suggestions aren')
        ->assertTableActionVisible('accept', 'late')
        ->callAction('addAmount', ['kind' => 'deduction', 'amount' => '250', 'reason' => 'Uniform'])
        ->callAction('addAmount', ['kind' => 'addition', 'amount' => '1,000', 'reason' => 'Holiday bonus'])
        ->assertSee(['She called that morning', 'Uniform', 'Holiday bonus', 'Left out']);
    expect($net())->toBe('5750.00');

    $uniform = MonthPayLine::query()->where('kind', PayLineKind::Deduction)->sole();
    $page->callTableAction('remove', "deduction-{$uniform->id}")->assertDontSee('Uniform');
    expect($net())->toBe('6000.00');
});

it('sends a month an accountant prepared for approval, and lets owners approve or send it back', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->missedAndLate)();
    ($this->signIn)($this->accountant);
    ($this->page)()
        ->assertActionHidden('approvePay')
        ->callAction('acceptAll')
        ->callAction('send')
        ->assertNotified('Sent to the owners.')
        ->assertActionHidden('send');

    ($this->signIn)($this->owner);
    $page = ($this->page)()->assertActionHidden('send');

    // More than a third is taken off, so the owner ticks that she agreed.
    $page->callAction('approvePay', ['agreed_in_writing' => false])->assertHasActionErrors(['agreed_in_writing']);
    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Waiting);

    ($this->page)()
        ->callAction('approvePay', ['agreed_in_writing' => true])
        ->assertNotified('Approved: 3,750.00 ETB for Hana Girma.')
        ->assertActionHidden('addAmount')
        ->assertTableActionHidden('change', 'missed')
        ->callAction('sendBack', ['reason' => 'She worked that day'])
        ->assertActionVisible('approvePay');
    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Preparing);
});

it('asks the owner to look again when the pay changed while they looked at it', function () {
    ($this->pays)($this->hana, '8,000');
    $list = ($this->list)()->mountTableAction('approvePay', $this->hana);
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Addition, Money::of('500'), 'Bonus', true, $this->owner);

    $list->callMountedTableAction()->assertNotified('The pay changed while you looked at it: it is now 8,500.00 ETB. Check it again.');
    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Preparing);

    $list->callTableAction('approvePay', $this->hana)->assertNotified('Approved: 8,500.00 ETB for Hana Girma.');
});

it('approves several people at once, but not someone who has to agree in writing first', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->pays)($this->dawit, '6,000');
    ($this->missedAndLate)();
    MonthPay::acceptAll($this->hana, $this->november, $this->owner);

    ($this->list)()
        ->callTableBulkAction('approveSelected', [$this->hana, $this->dawit])
        ->assertNotified('1 person\'s pay approved.');

    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Preparing)
        ->and(($this->sheet)($this->dawit)->status)->toBe(MonthPayStatus::Approved);
});

it('warns when salaries are recorded as expenses too', function () {
    ($this->pays)($this->hana, '8,000');
    $salaries = ExpenseCategory::defaultOf($this->gym->id, DefaultExpenseCategory::Salaries);
    ($this->list)()->assertDontSee('Salaries are also a repeating expense');

    Expense::record($this->owner, $salaries, Money::of('2,000'), CarbonImmutable::parse('2026-11-28'), PaymentMethod::Cash, null, 'Hana Girma');
    RepeatingExpense::start($this->owner, $salaries, Money::of('5,000'), PaymentMethod::Cash, null, 25, CarbonImmutable::parse('2026-12-01'));

    ($this->list)()->assertSee('Salary expense: 2,000.00 ETB')
        ->filterTable('month', '2026-12')
        ->assertSee('Salaries are also a repeating expense')
        ->assertDontSee('Salary expense: 2,000.00 ETB');
    ($this->page)()->assertSee('already name them, for 2,000.00 ETB');
});

it('lets owners alone change how pay is worked out, and offers tax and pension for each person then', function () {
    ($this->list)()->mountTableAction('setPay', $this->hana)->assertMountedActionModalDontSee('Take income tax');

    Livewire::test(GymSettings::class)
        ->callAction(TestAction::make('changePaySettings')->schemaComponent('staff-pay'), ['takes_tax' => true, 'takes_pension' => true, 'extra_hours_percent' => 125])
        ->assertHasNoActionErrors();
    Livewire::test(GymSettings::class)->assertSee('125%');
    expect(PaySettings::of($this->gym)->only(['takes_tax', 'takes_pension', 'extra_hours_percent']))->toBe(['takes_tax' => true, 'takes_pension' => true, 'extra_hours_percent' => 125]);

    ($this->signIn)($this->accountant);
    ($this->list)()
        ->assertActionHidden('changePaySettings')
        ->mountTableAction('setPay', $this->hana)
        ->setTableActionData(['basis' => 'monthly', 'amount' => '10,000', 'starts_on' => '2026-11-01', 'takes_tax' => true, 'takes_pension' => true])
        ->assertMountedActionModalSee('7,650.00 ETB a month, after 1,650.00 ETB income tax and 700.00 ETB pension')
        ->callMountedTableAction();
    expect(($this->sheet)()->net()->toDecimal())->toBe('7650.00');
});

it('doesn\'t let an accountant set or prepare their own pay or an owner\'s', function () {
    ($this->pays)($this->accountant, '8,000');
    ($this->signIn)($this->accountant);

    ($this->list)()
        ->assertTableActionVisible('setPay', $this->hana)
        ->assertTableActionHidden('setPay', $this->accountant)
        ->assertTableActionHidden('setPay', $this->owner);
    ($this->page)($this->accountant)->assertOk()->assertActionHidden('addAmount')->assertActionHidden('send');
});

it('keeps pay to owners and accountants, each for the people they cover', function () {
    ($this->pays)($this->hana, '8,000');
    ($this->signIn)(Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager, 'works_at_all_branches' => true]));
    Livewire::test(StaffPay::class)->assertForbidden();
    ($this->page)()->assertForbidden();

    // An accountant of one branch doesn't see those who also work elsewhere.
    $other = Branch::factory()->for($this->gym)->create();
    $this->accountant->assignToBranches($this->main);
    $this->hana->assignToBranches($this->main, $other);
    ($this->signIn)($this->accountant->refresh());
    ($this->list)()->assertOk()->assertCanNotSeeTableRecords([$this->hana]);
    ($this->page)()->assertRedirect();
});
