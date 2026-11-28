<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->rent = ExpenseCategory::query()->where('default_key', DefaultExpenseCategory::Rent)->sole();
});

function runRepeatingAt(string $moment): void
{
    test()->travelTo(CarbonImmutable::parse($moment, 'Africa/Addis_Ababa'));
    test()->artisan('expenses:record-repeating')->assertSuccessful();
}

/**
 * @return list<string>
 */
function recordedRentDays(): array
{
    return Expense::query()->orderBy('paid_on')->pluck('paid_on')->map(fn (mixed $day): string => CarbonImmutable::parse($day)->toDateString())->all();
}

it('records the expense on its day each month from 06:00 where the gym is, once', function () {
    RepeatingExpense::start($this->owner, $this->rent, Money::of('15,000'), PaymentMethod::BankTransfer, null, 1, CarbonImmutable::parse('2026-12-01'), payee: 'Ato Kebede');

    runRepeatingAt('2026-12-01 05:30');
    expect(recordedRentDays())->toBe([]);

    runRepeatingAt('2026-12-01 06:10');
    runRepeatingAt('2026-12-01 07:10');
    runRepeatingAt('2027-01-01 06:10');

    $expense = Expense::query()->orderBy('id')->first();

    expect(recordedRentDays())->toBe(['2026-12-01', '2027-01-01'])
        ->and($expense?->recorded_by_staff_id)->toBeNull()
        ->and($expense?->payee)->toBe('Ato Kebede')
        ->and($expense?->amount->toDecimal())->toBe('15000.00');
});

it('catches up on missed months, at most 2 months back', function () {
    $this->travelTo(CarbonImmutable::parse('2026-08-01 10:00', 'Africa/Addis_Ababa'));
    RepeatingExpense::start($this->owner, $this->rent, Money::of('15,000'), PaymentMethod::BankTransfer, null, 5, CarbonImmutable::parse('2026-08-01'));

    runRepeatingAt('2026-11-28 10:00');

    expect(recordedRentDays())->toBe(['2026-10-05', '2026-11-05']);
});

it('records the new amount from the month after a change, and nothing after it is stopped or ends', function () {
    $repeating = RepeatingExpense::start($this->owner, $this->rent, Money::of('15,000'), PaymentMethod::Cash, null, 1, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-02-15'));

    runRepeatingAt('2026-12-01 08:00');
    $repeating->change($this->owner, Money::of('16,000'), null, null);
    runRepeatingAt('2027-01-01 08:00');
    runRepeatingAt('2027-02-01 08:00');
    runRepeatingAt('2027-03-01 08:00');

    expect(Expense::query()->orderBy('paid_on')->get()->map(fn (Expense $expense): string => $expense->amount->toDecimal())->all())
        ->toBe(['15000.00', '16000.00', '16000.00'])
        ->and($repeating->refresh()->nextOn(CarbonImmutable::parse('2027-03-01')))->toBeNull();

    $other = RepeatingExpense::start($this->owner, $this->rent, Money::of('1,000'), PaymentMethod::Cash, null, 10, CarbonImmutable::parse('2027-03-01'));
    $other->stop($this->owner);
    runRepeatingAt('2027-03-10 08:00');

    expect(Expense::query()->count())->toBe(3);
});

it('refuses a day after the 28th, an end before the start, and what the staff member couldn\'t record', function () {
    expect(fn () => RepeatingExpense::start($this->owner, $this->rent, Money::of('10'), PaymentMethod::Cash, null, 31, CarbonImmutable::parse('2026-12-01')))->toThrow(ExpenseRefused::class, '1 to 28')
        ->and(fn () => RepeatingExpense::start($this->owner, $this->rent, Money::of('10'), PaymentMethod::Cash, null, 1, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-11-01')))->toThrow(ExpenseRefused::class, 'end before')
        ->and(fn () => RepeatingExpense::start($this->owner, $this->rent, Money::zero(), PaymentMethod::Cash, null, 1, CarbonImmutable::parse('2026-12-01')))->toThrow(ExpenseRefused::class, 'how much');
});
