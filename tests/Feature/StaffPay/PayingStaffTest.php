<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\AuthorityPayment;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SalariesElsewhere;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\TrainerPay;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->november = CarbonImmutable::parse('2026-11-01');
    $this->december = CarbonImmutable::parse('2026-12-01');

    $this->pays = fn (string $salary, ?Staff $staff = null, bool $tax = false, bool $pension = false): PayTerms => PayTerms::setFor($staff ?? $this->hana, PayBasis::Monthly, Money::of($salary), $this->november, $tax, $pension, $this->owner);
    $this->how = fn (string $on = '2026-12-01', PaymentMethod $method = PaymentMethod::BankTransfer, ?string $reference = 'FT26335XYZ'): PaidHow => PaidHow::of($this->gym, CarbonImmutable::parse($on), $method, $reference);
    $this->sheet = fn (?CarbonImmutable $month = null, ?Staff $staff = null): PaySheet => app(PaySheets::class)->for(($staff ?? $this->hana)->refresh(), $month ?? $this->november, CarbonImmutable::now());
    $this->approve = fn (?CarbonImmutable $month = null, ?Staff $staff = null): MonthPay => MonthPay::approve($staff ?? $this->hana, $month ?? $this->november, ($this->sheet)($month, $staff)->net(), true, $this->owner);
    $this->give = fn (string $amount, int $months, string $on = '2026-11-20'): SalaryAdvance => SalaryAdvance::give($this->hana, Money::of($amount), $months, ($this->how)($on, PaymentMethod::Cash, null), $this->owner);
    // What the advances suggest taking back in a month, such as "-1000.00".
    $this->suggested = fn (?CarbonImmutable $month = null): ?string => ($this->sheet)($month)->suggestionOf(PayLineKind::Advance)?->amount->toDecimal();
    $this->left = fn (): string => SalaryAdvance::leftOf([$this->hana->id])[$this->hana->id]->toDecimal();
    $this->refusal = function (Closure $try): string {
        try {
            $try();
        } catch (PayRefused|ExpenseRefused $refusal) {
            return "{$refusal->field}: {$refusal->getMessage()}";
        }

        return 'not refused';
    };
    $this->logged = fn (ActivityAction $action): string => MoneyLogText::of(ActivityRecord::query()->where('action', $action)->latest('id')->firstOrFail());
});

it('records one whole-gym expense with no name when someone is paid, and only once', function () {
    ($this->pays)('8,000');
    ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Salaries)->firstOrFail()->delete();
    $pay = ($this->approve)();
    $sameAgain = MonthPay::query()->findOrFail($pay->id);
    $pay->markPaid(($this->how)(), $this->owner);

    $expense = Expense::query()->sole();
    expect($pay->status())->toBe(MonthPayStatus::Paid)
        ->and($pay->expense_id)->toBe($expense->id)
        ->and($expense->amount->toDecimal())->toBe('8000.00')
        ->and($expense->category->default_key)->toBe(DefaultExpenseCategory::Salaries)
        ->and([$expense->branch_id, $expense->payee, $expense->note])->toBe([null, null, null])
        ->and($expense->reference)->toBe('FT26335XYZ')
        ->and($expense->staffPayText())->toBe('Staff pay for Nov 2026')
        ->and(($this->refusal)(fn () => $sameAgain->markPaid(($this->how)(), $this->owner)))->toBe('month: This pay is already marked paid.')
        ->and(($this->refusal)(fn () => $pay->sendBack($this->owner, 'Wrong')))->toBe('month: This pay is already marked paid.')
        ->and(($this->refusal)(fn () => $expense->void($this->owner, 'Mistake')))->toBe('expense: This expense is part of staff pay. Undo it there, and it is voided too.')
        ->and(Expense::query()->count())->toBe(1)
        ->and(($this->logged)(ActivityAction::PayPaid))->toBe('Hana Girma\'s pay for Nov 2026: 8,000.00 ETB by Bank transfer, paid on 1 Dec 2026')
        ->and(ActivityRecord::query()->where('action', ActivityAction::ExpenseRecorded)->exists())->toBeFalse();

    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    expect(Expense::query()->seenBy($manager)->exists())->toBeFalse()
        ->and(Expense::query()->seenBy($this->owner)->exists())->toBeTrue();
});

it('voids the expense when a payment is undone, and lets it be paid again', function () {
    ($this->pays)('8,000');
    $pay = ($this->approve)();
    expect(($this->refusal)(fn () => $pay->undoPayment($this->owner, 'Mistake')))->toBe('month: This pay isn\'t marked paid.');

    $pay->markPaid(($this->how)(), $this->owner);
    expect(($this->refusal)(fn () => $pay->undoPayment($this->owner, ' ')))->toBe('reason: Say why.');
    $pay->undoPayment($this->owner, 'Paid by cash instead.');

    expect($pay->status())->toBe(MonthPayStatus::Approved)
        ->and(Expense::query()->counted()->exists())->toBeFalse()
        ->and(($this->logged)(ActivityAction::PayPaymentUndone))->toBe('Hana Girma\'s pay of 8,000.00 ETB for Nov 2026 no longer marked paid: Paid by cash instead.');

    $pay->markPaid(($this->how)(method: PaymentMethod::Cash), $this->owner);
    expect(Expense::query()->counted()->sole()->method)->toBe(PaymentMethod::Cash);
});

it('pays only what is approved, with a method of the desk, today or before', function () {
    ($this->pays)('8,000');
    $pay = MonthPay::send($this->hana, $this->november, $this->owner);

    expect(($this->refusal)(fn () => $pay->markPaid(($this->how)(), $this->owner)))->toBe('month: This pay isn\'t approved yet. An owner approves it first.')
        ->and(($this->refusal)(fn () => ($this->how)('2026-12-03')))->toBe('paid_on: The day it was paid can\'t be after today.')
        ->and(($this->refusal)(fn () => ($this->how)(method: PaymentMethod::Chapa)))->toBe('method: Choose cash, Telebirr, CBE Birr or a bank transfer.');
});

it('takes an advance back in equal parts, and catches up on a month that left it out', function () {
    ($this->pays)('8,000');
    ($this->give)('3,000', 3);

    expect(Expense::query()->sole()->staff_pay_kind)->toBe(StaffPayExpense::Advance)
        ->and(($this->logged)(ActivityAction::AdvanceGiven))->toBe('Advance of 3,000.00 ETB to Hana Girma by Cash, taken back over 3 months')
        ->and(($this->suggested)())->toBe('-1000.00')
        ->and(($this->sheet)()->net()->toDecimal())->toBe('8000.00', 'only suggested');

    MonthPay::decide($this->hana, $this->november, PayLineKind::Advance, Money::zero(), $this->owner);
    ($this->approve)();
    expect(($this->suggested)($this->december))->toBe('-2000.00')
        ->and(($this->refusal)(fn () => MonthPay::decide($this->hana, $this->december, PayLineKind::Advance, Money::of('3,001'), $this->owner)))->toBe('amount: Only 3,000.00 ETB of their advances is left to take back.');

    MonthPay::decide($this->hana, $this->december, PayLineKind::Advance, Money::of('2,500'), $this->owner);
    $pay = ($this->approve)($this->december);
    $pay->markPaid(($this->how)(), $this->owner);

    expect(($this->sheet)($this->december)->net()->toDecimal())->toBe('5500.00')
        ->and(($this->left)())->toBe('500.00')
        // The advance and the rest of the pay add up to the salary: nothing counts twice.
        ->and(Expense::totalsOf(Expense::query())['spent']->toDecimal())->toBe('8500.00');

    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Africa/Addis_Ababa'));
    expect(($this->suggested)(CarbonImmutable::parse('2027-01-01')))->toBe('-500.00');
});

it('takes back no more than the pay has left, and pays out nothing when an advance took it all', function () {
    ($this->pays)('8,000');
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('500'), 'Lost key', false, $this->owner);
    ($this->give)('9,000', 1);
    expect(($this->suggested)())->toBe('-7500.00');

    MonthPay::acceptAll($this->hana, $this->november, $this->owner);
    $pay = ($this->approve)();
    $pay->markPaid(($this->how)(), $this->owner);

    expect($pay->status())->toBe(MonthPayStatus::Paid)
        ->and($pay->expense_id)->toBeNull()
        ->and(($this->left)())->toBe('1500.00')
        ->and(($this->suggested)($this->december))->toBe('-1500.00');
});

it('suggests all that is left of an advance in the month someone leaves', function () {
    ($this->pays)('8,000');
    ($this->give)('3,000', 6);
    expect(($this->suggested)())->toBe('-500.00');

    $this->hana->forceFill(['deleted_at' => CarbonImmutable::parse('2026-11-30 12:00', 'Africa/Addis_Ababa')->utc()])->save();
    expect(($this->suggested)())->toBe('-3000.00');
});

it('starts taking an advance back after the months approved already, and refuses one it can\'t give', function () {
    ($this->pays)('8,000');
    ($this->approve)();
    $advance = ($this->give)('1,000', 1);
    $new = Staff::factory()->for($this->gym)->create();

    expect($advance->first_month->toDateString())->toBe('2026-12-01')
        ->and(($this->refusal)(fn () => ($this->give)('1,000', 13)))->toBe('months: An advance is taken back over 1 to 12 months.')
        ->and(($this->refusal)(fn () => ($this->give)('0', 1)))->toBe('amount: Enter an amount above zero.')
        ->and(($this->refusal)(fn () => SalaryAdvance::give($new, Money::of('100'), 1, ($this->how)(), $this->owner)))->toBe('staff_id: This person isn\'t paid here now. Set their pay first.');
});

it('cancels an advance until some of it is taken back', function () {
    ($this->pays)('8,000');
    $mistake = ($this->give)('1,000', 1);
    $mistake->cancel($this->owner, 'Never handed over.');

    expect(($this->left)())->toBe('0.00')
        ->and(Expense::query()->counted()->exists())->toBeFalse()
        ->and(($this->refusal)(fn () => $mistake->cancel($this->owner, 'Again')))->toBe('advance: This advance is already cancelled.');

    $advance = ($this->give)('1,000', 2);
    MonthPay::acceptAll($this->hana, $this->november, $this->owner);
    ($this->approve)();
    expect(($this->refusal)(fn () => $advance->cancel($this->owner, 'Mistake')))->toBe('advance: Some of this advance was taken back from their pay already, so it can\'t be cancelled.');
});

it('adds up the tax and pension owed for a month, and records each as paid over once', function () {
    PaySettings::of($this->gym)->set(true, true, 150);
    $sara = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    ($this->pays)('10,000', tax: true, pension: true);
    ($this->pays)('7,000', $sara, tax: true, pension: true);
    ($this->approve)();
    $figures = fn (): array => array_map(fn (array $one): array => [$one['owed']->toDecimal(), $one['left']->toDecimal()], AuthorityPayment::standingsOf($this->november));

    // Tax of 1,650 on Hana's; 7% and 11% of 10,000.
    expect($figures())->toBe(['income_tax' => ['1650.00', '1650.00'], 'pension' => ['1800.00', '1800.00']]);

    $payment = AuthorityPayment::record($this->gym, StaffPayExpense::IncomeTax, $this->november, ($this->how)(), $this->owner);
    expect($payment->expense->category->default_key)->toBe(DefaultExpenseCategory::Taxes)
        ->and($payment->expense->staffPayText())->toBe('Income tax for Nov 2026')
        ->and(($this->refusal)(fn () => AuthorityPayment::record($this->gym, StaffPayExpense::IncomeTax, $this->november, ($this->how)(), $this->owner)))->toBe('month: Nothing is left to pay over for this month.')
        ->and(($this->logged)(ActivityAction::PayTaxPaid))->toBe('Income tax for Nov 2026 paid over: 1,650.00 ETB by Bank transfer, on 1 Dec 2026');

    // Sara's pay is approved afterwards, so her tax of 900 is still to go.
    ($this->approve)(staff: $sara);
    expect($figures()['income_tax'])->toBe(['2550.00', '900.00']);

    $payment->undo($this->owner, 'Wrong month.');
    expect($figures()['income_tax'])->toBe(['2550.00', '2550.00'])
        ->and(Expense::query()->counted()->exists())->toBeFalse()
        ->and(($this->refusal)(fn () => $payment->undo($this->owner, 'Again')))->toBe('payment: This is already undone.');
});

it('no longer records a trainer\'s sessions on Trainer pay from the month their staff pay starts', function () {
    [$onPay, $notOnPay] = Staff::factory()->for($this->gym)->count(2)->create(['role' => StaffRole::Trainer])->all();
    PayTerms::setFor($onPay, PayBasis::Sessions, null, $this->november, false, false, $this->owner);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(TrainerPay::class)
        ->assertTableActionHidden('recordPayout', $onPay)
        ->assertTableActionVisible('recordPayout', $notOnPay)
        ->filterTable('month', '2026-10')
        ->assertTableActionVisible('recordPayout', $onPay);
});

it('finds salaries still recorded as ordinary expenses in the month', function () {
    ($this->pays)('8,000');
    $salaries = ExpenseCategory::defaultOf($this->gym->id, DefaultExpenseCategory::Salaries);
    $rent = ExpenseCategory::defaultOf($this->gym->id, DefaultExpenseCategory::Rent);
    $spend = fn (ExpenseCategory $category, string $amount, string $on, string $payee): Expense => Expense::record($this->owner, $category, Money::of($amount), CarbonImmutable::parse($on), PaymentMethod::Cash, null, $payee);
    $spend($salaries, '2,000', '2026-11-28', ' hana girma ');
    $spend($salaries, '1,000', '2026-11-05', 'Hana Girma')->void($this->owner, 'Twice');
    $spend($salaries, '4,000', '2026-12-01', 'Hana Girma');
    $spend($rent, '9,000', '2026-11-28', 'Hana Girma');
    ($this->approve)()->markPaid(($this->how)('2026-11-30'), $this->owner);
    RepeatingExpense::start($this->owner, $salaries, Money::of('5,000'), PaymentMethod::Cash, null, 25, $this->december);

    expect(array_map(fn (Money $paid): string => $paid->toDecimal(), SalariesElsewhere::naming(collect([$this->hana, $this->owner]), $this->november)))->toBe([$this->hana->id => '2000.00'])
        ->and(SalariesElsewhere::repeatingIn($this->november))->toBe(0)
        ->and(SalariesElsewhere::repeatingIn($this->december))->toBe(1);
});
