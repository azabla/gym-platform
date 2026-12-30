<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SheetLine;
use App\Domains\Shared\Money\Money;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * Allowances and deductions that repeat every month (ADR 0086). November 2026
 * has 30 days.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);

    $this->month = fn (string $month): CarbonImmutable => CarbonImmutable::parse("{$month}-01");
    $this->pays = fn (string $amount = '10,000', string $from = '2026-11-01', bool $takesTax = false, PayBasis $basis = PayBasis::Monthly): PayTerms => PayTerms::setFor($this->hana, $basis, $basis->hasAmount() ? Money::of($amount) : null, CarbonImmutable::parse($from), $takesTax, $takesTax, $this->owner);
    $this->allowance = fn (string $amount = '1,000', string $untaxed = '0', string $first = '2026-11', ?string $last = null, string $name = 'Transport'): RepeatingAmount => RepeatingAmount::start($this->hana, PayLineKind::Allowance, $name, Money::of($amount), Money::of($untaxed), ($this->month)($first), $last === null ? null : ($this->month)($last), $this->owner);
    $this->deduction = fn (string $amount = '200', string $first = '2026-11'): RepeatingAmount => RepeatingAmount::start($this->hana, PayLineKind::RepeatingDeduction, 'Uniform', Money::of($amount), Money::zero(), ($this->month)($first), null, $this->owner);
    $this->sheet = fn (string $month = '2026-11'): PaySheet => app(PaySheets::class)->for($this->hana->refresh(), ($this->month)($month), CarbonImmutable::now());
    $this->lines = fn (string $month = '2026-11'): array => array_map(fn (SheetLine $line): string => $line->kind->value.' '.$line->amount->toDecimal(), ($this->sheet)($month)->lines);
    $this->approve = fn (string $month = '2026-11'): MonthPay => MonthPay::approve($this->hana, ($this->month)($month), ($this->sheet)($month)->net(), false, $this->owner);
    $this->refusal = function (Closure $try): string {
        try {
            $try();
        } catch (PayRefused $refusal) {
            return $refusal->field;
        }

        return 'not refused';
    };
});

it('counts every month by itself, several at once, until it is stopped', function () {
    ($this->pays)();
    $transport = ($this->allowance)();
    ($this->allowance)('500', name: 'Phone', last: '2026-12');
    ($this->deduction)(first: '2026-12');

    expect(($this->lines)())->toBe(['salary 10000.00', 'allowance 1000.00', 'allowance 500.00'])
        ->and(array_column(($this->sheet)()->lines, 'note'))->toBe([null, 'Transport', 'Phone'])
        ->and(($this->lines)('2026-12'))->toBe(['salary 10000.00', 'allowance 1000.00', 'allowance 500.00', 'repeating_deduction -200.00'])
        ->and(($this->lines)('2027-01'))->toBe(['salary 10000.00', 'allowance 1000.00', 'repeating_deduction -200.00']);

    $transport->stopAfter(($this->month)('2026-11'), $this->owner);
    expect(($this->lines)('2026-12'))->toBe(['salary 10000.00', 'allowance 500.00', 'repeating_deduction -200.00'])
        ->and(($this->lines)())->toBe(['salary 10000.00', 'allowance 1000.00', 'allowance 500.00']);
});

it('takes income tax from the taxed part only, and no pension from any of it', function (string $untaxed, array $taken, string $net) {
    PaySettings::of($this->gym)->set(true, true, 150);
    ($this->pays)(takesTax: true);
    ($this->allowance)('1,000', $untaxed);

    // On 10,000 birr the tax is 1,650, and 30% of what is above it; the pension is 7% of the salary.
    expect(($this->lines)())->toBe(['salary 10000.00', 'allowance 1000.00', ...$taken])
        ->and(($this->sheet)()->net()->toDecimal())->toBe($net);

    ($this->approve)();
    expect(($this->sheet)()->net()->toDecimal())->toBe($net)
        ->and(($this->lines)())->toBe(['salary 10000.00', 'allowance 1000.00', ...$taken]);
})->with([
    'none of it untaxed' => ['0', ['income_tax -1950.00', 'pension -700.00'], '8350.00'],
    'a part untaxed' => ['600', ['income_tax -1770.00', 'pension -700.00'], '8530.00'],
    'all untaxed' => ['1,000', ['income_tax -1650.00', 'pension -700.00'], '8650.00'],
]);

it('gives an allowance for the days someone was here, and takes a deduction whole', function () {
    ($this->pays)('9,000', '2026-11-11');
    ($this->allowance)('900', '600');
    ($this->deduction)();

    expect(($this->lines)())->toBe(['salary 6000.00', 'allowance 600.00', 'repeating_deduction -200.00'])
        ->and(($this->sheet)()->lines[1]->details)->toMatchArray(['days' => 20, 'of_days' => 30, 'untaxed_minor' => 40000])
        ->and(($this->sheet)()->lines[1]->taxed()->toDecimal())->toBe('200.00');

    // Left on 20 November, so ten days.
    $this->hana->forceFill(['deleted_at' => CarbonImmutable::parse('2026-11-20 20:00', 'Africa/Addis_Ababa')->utc()])->save();
    expect(($this->lines)())->toBe(['salary 3000.00', 'allowance 300.00', 'repeating_deduction -200.00']);
});

it('counts for someone paid by the hour or for sessions only too', function (PayBasis $basis, array $lines) {
    ($this->pays)('100', basis: $basis);
    ($this->allowance)();

    expect(($this->lines)())->toBe($lines);
})->with([
    'hourly' => [PayBasis::Hourly, ['hours 0.00', 'allowance 1000.00']],
    'sessions only' => [PayBasis::Sessions, ['sessions 0.00', 'allowance 1000.00']],
]);

it('changes from a month on, and the months before keep what they had', function () {
    ($this->pays)();
    $was = ($this->allowance)(last: '2027-03');
    $was->leaveOut(($this->month)('2026-12'));
    $was->leaveOut(($this->month)('2027-02'));
    ($this->approve)();
    $changed = $was->changeFrom(($this->month)('2027-01'), Money::of('1,500'), Money::of('300'), $this->owner);

    expect(($this->lines)())->toBe(['salary 10000.00', 'allowance 1000.00'])
        ->and(($this->lines)('2026-12'))->toBe(['salary 10000.00'])
        ->and(($this->lines)('2027-01'))->toBe(['salary 10000.00', 'allowance 1500.00'])
        ->and(($this->lines)('2027-02'))->toBe(['salary 10000.00'])
        ->and(($this->lines)('2027-04'))->toBe(['salary 10000.00'])
        ->and($was->refresh()->months_left_out)->toBe(['2026-12-01'])
        ->and($changed->months_left_out)->toBe(['2027-02-01'])
        ->and($changed->untaxed->toDecimal())->toBe('300.00');

    // From its own first month, it is put right where it is.
    expect($changed->changeFrom(($this->month)('2027-01'), Money::of('1,600'), Money::zero(), $this->owner)->is($changed))->toBeTrue()
        ->and(RepeatingAmount::query()->count())->toBe(2)
        ->and(($this->lines)('2027-01'))->toBe(['salary 10000.00', 'allowance 1600.00']);
});

it('is left out of a single month, and put back', function () {
    ($this->pays)();
    $transport = ($this->allowance)();
    $transport->leaveOut(($this->month)('2026-11'));
    $transport->leaveOut(($this->month)('2026-11'));

    expect(($this->lines)())->toBe(['salary 10000.00'])
        ->and($transport->months_left_out)->toBe(['2026-11-01'])
        ->and(($this->lines)('2026-12'))->toBe(['salary 10000.00', 'allowance 1000.00']);

    $transport->putBack(($this->month)('2026-11'));
    expect(($this->lines)())->toBe(['salary 10000.00', 'allowance 1000.00']);
});

it('never changes a month that is approved, and works it out afresh once it is sent back', function () {
    ($this->pays)();
    $transport = ($this->allowance)();
    $stopped = ($this->allowance)('100', name: 'Phone', last: '2026-11');
    $pay = ($this->approve)('2026-12');

    expect(($this->refusal)(fn () => ($this->allowance)(name: 'Housing')))->toBe('starts_on')
        ->and(($this->refusal)(fn () => ($this->allowance)(name: 'Housing', last: '2026-11')))->toBe('not refused')
        ->and(($this->refusal)(fn () => $transport->changeFrom(($this->month)('2026-12'), Money::of('5'), Money::zero(), $this->owner)))->toBe('starts_on')
        ->and(($this->refusal)(fn () => $transport->changeFrom(($this->month)('2027-01'), Money::of('1,100'), Money::zero(), $this->owner)))->toBe('not refused')
        ->and(($this->refusal)(fn () => $transport->leaveOut(($this->month)('2026-12'))))->toBe('starts_on')
        ->and(($this->refusal)(fn () => $transport->stopAfter(($this->month)('2026-11'), $this->owner)))->toBe('starts_on')
        ->and(($this->refusal)(fn () => $transport->stopAfter(($this->month)('2026-10'), $this->owner)))->toBe('starts_on')
        ->and(($this->refusal)(fn () => $stopped->stopAfter(null, $this->owner)))->toBe('starts_on')
        ->and(($this->refusal)(fn () => $stopped->stopAfter(($this->month)('2027-01'), $this->owner)))->toBe('starts_on')
        ->and(($this->lines)('2026-12'))->toBe(['salary 10000.00', 'allowance 1000.00']);

    $pay->sendBack($this->owner, 'Phone was forgotten');
    $stopped->stopAfter(null, $this->owner);
    expect(($this->lines)('2026-12'))->toBe(['salary 10000.00', 'allowance 1000.00', 'allowance 100.00']);
});

it('is taken away altogether when it was started by mistake', function () {
    ($this->pays)();
    ($this->allowance)()->stopAfter(($this->month)('2026-10'), $this->owner);

    expect(RepeatingAmount::query()->count())->toBe(0)
        ->and(($this->lines)())->toBe(['salary 10000.00']);
});

it('counts towards the third the gym may take off, and never pays below zero', function () {
    ($this->pays)('900');
    ($this->deduction)('301');
    expect(MonthPay::refusalToApprove(($this->sheet)(), false)?->field)->toBe('agreed_in_writing');

    ($this->deduction)('700');
    expect(MonthPay::refusalToApprove(($this->sheet)(), true)?->field)->toBe('net');
});

it('refuses an amount, a name, a month or a person it can\'t be for', function (Closure $start, string $field) {
    ($this->pays)();
    expect(($this->refusal)(fn () => $start->call($this)))->toBe($field);
})->with([
    'nothing' => [fn () => ($this->allowance)('0'), 'amount'],
    'more untaxed than it is' => [fn () => ($this->allowance)('500', '501'), 'untaxed'],
    'an untaxed deduction' => [fn () => RepeatingAmount::start($this->hana, PayLineKind::RepeatingDeduction, 'Uniform', Money::of('100'), Money::of('50'), ($this->month)('2026-11'), null, $this->owner), 'untaxed'],
    'a kind that doesn\'t repeat' => [fn () => RepeatingAmount::start($this->hana, PayLineKind::Salary, 'Salary', Money::of('100'), Money::zero(), ($this->month)('2026-11'), null, $this->owner), 'amount'],
    'no name' => [fn () => ($this->allowance)(name: ' '), 'name'],
    'before last month' => [fn () => ($this->allowance)(first: '2026-10'), 'starts_on'],
    'over a year ahead' => [fn () => ($this->allowance)(first: '2028-01'), 'starts_on'],
    'a last month before the first' => [fn () => ($this->allowance)(first: '2026-12', last: '2026-11'), 'last_month'],
    'someone not paid here' => [fn () => RepeatingAmount::start($this->owner, PayLineKind::Allowance, 'Phone', Money::of('100'), Money::zero(), ($this->month)('2026-11'), null, $this->owner), 'staff_id'],
    'someone archived' => [function () {
        $this->hana->delete();
        ($this->allowance)();
    }, 'staff_id'],
    'a month after it stops' => [fn () => ($this->allowance)(last: '2026-11')->leaveOut(($this->month)('2026-12')), 'month'],
]);

it('is written in the money log, among what only those who see pay read', function () {
    ($this->pays)();
    $transport = ($this->allowance)('1,000', '600', last: '2027-05');
    $transport->changeFrom(($this->month)('2026-12'), Money::of('1,200'), Money::zero(), $this->owner)->stopAfter(null, $this->owner);
    $uniform = ($this->deduction)();
    $uniform->stopAfter(($this->month)('2026-12'), $this->owner);
    $uniform->stopAfter(($this->month)('2026-10'), $this->owner);

    $records = ActivityRecord::query()->where('action', 'like', 'repeating_amount%')->orderBy('id')->get();
    expect($records->map(MoneyLogText::of(...))->all())->toBe([
        'Hana Girma: Transport, 1,000.00 ETB added every month from Nov 2026 until May 2027 (600.00 ETB of it untaxed)',
        'Hana Girma: Transport from Dec 2026: 1,200.00 ETB every month, was 1,000.00 ETB',
        'Hana Girma: Transport of 1,200.00 ETB carries on every month',
        'Hana Girma: Uniform, 200.00 ETB taken off every month from Nov 2026',
        'Hana Girma: Uniform of 200.00 ETB stops after Dec 2026',
        'Hana Girma: Uniform of 200.00 ETB every month taken away',
    ])->and($records->every(fn (ActivityRecord $record): bool => in_array($record->action, ActivityAction::aboutStaffPay(), true)))->toBeTrue();
});

it('forgets what it was for when a closed gym is erased', function () {
    ($this->pays)();
    ($this->allowance)(name: 'Rent for Hana');
    ($this->approve)();
    $this->gym->close(User::factory()->create(['is_platform_admin' => true]), 'Closing');
    $this->travelTo(CarbonImmutable::now()->addDays(Organization::DAYS_UNTIL_ERASED + 1));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    expect(DB::table('repeating_amounts')->pluck('name')->all())->toBe([''])
        ->and(DB::table('month_pay_lines')->where('note', 'like', '%Hana%')->count())->toBe(0);
});
