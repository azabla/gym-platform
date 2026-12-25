<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shared\Money\Money;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->set = fn (PayBasis $basis, ?string $amount, string $from): PayTerms => PayTerms::setFor($this->hana->refresh(), $basis, $amount === null ? null : Money::of($amount), CarbonImmutable::parse($from), false, false, $this->owner);
    // What Hana is paid in a month, such as "monthly 10,000.00 ETB".
    $this->paidIn = function (string $month): ?string {
        $terms = PayTerms::inMonth(CarbonImmutable::parse($month))[$this->hana->id] ?? null;

        return $terms === null ? null : trim($terms->basis->value.' '.$terms->amount?->format());
    };
    $this->log = fn (): array => ActivityRecord::query()->where('action', ActivityAction::PayTermsSet)->orderBy('id')->get()->map(MoneyLogText::of(...))->all();
});

it('keeps what someone was paid in past months when their pay changes', function () {
    ($this->set)(PayBasis::Monthly, '10,000', '2026-11-10');
    ($this->set)(PayBasis::Monthly, '12,000', '2027-01-01');

    expect(($this->paidIn)('2026-10-01'))->toBeNull()
        ->and(($this->paidIn)('2026-11-01'))->toBe('monthly 10,000.00 ETB')
        ->and(($this->paidIn)('2026-12-01'))->toBe('monthly 10,000.00 ETB')
        ->and(($this->paidIn)('2027-03-01'))->toBe('monthly 12,000.00 ETB')
        ->and(($this->log)())->toBe([
            'Hana Girma\'s pay from 10 Nov 2026: 10,000.00 ETB a month',
            'Hana Girma\'s pay from 1 Jan 2027: 12,000.00 ETB a month, was 10,000.00 ETB a month',
        ]);
});

it('replaces what was set for the same month, also from a salary to sessions only', function () {
    ($this->set)(PayBasis::Monthly, '10,000', '2026-12-05');
    $terms = ($this->set)(PayBasis::Sessions, null, '2026-12-01');

    expect(PayTerms::query()->count())->toBe(1)
        ->and($terms->refresh()->amount)->toBeNull()
        ->and($terms->starts_on->toDateString())->toBe('2026-12-01')
        ->and(($this->paidIn)('2026-12-01'))->toBe('sessions')
        ->and(($this->log)()[1])->toBe('Hana Girma\'s pay from 1 Dec 2026: for sessions only, was 10,000.00 ETB a month');

    ($this->set)(PayBasis::Hourly, '80', '2026-12-01');
    ($this->set)(PayBasis::Hourly, '95', '2026-12-01');

    expect(($this->paidIn)('2026-12-01'))->toBe('hourly 95.00 ETB');
});

it('stops paying someone from a month on, and starts them again partway through another', function () {
    ($this->set)(PayBasis::Monthly, '10,000', '2026-11-01');
    ($this->set)(PayBasis::None, null, '2026-12-01');
    ($this->set)(PayBasis::Hourly, '90', '2027-02-15');

    expect(($this->paidIn)('2026-12-01'))->toBeNull()
        ->and(($this->paidIn)('2027-01-01'))->toBeNull()
        ->and(($this->paidIn)('2027-02-01'))->toBe('hourly 90.00 ETB');
});

it('refuses a day, an amount or a person it can\'t be set for', function (Closure $set, string $field, string $message) {
    expect(fn () => $set($this))->toThrow(function (PayRefused $refusal) use ($field, $message): void {
        expect($refusal->field)->toBe($field)->and($refusal->getMessage())->toBe($message);
    });

    expect(PayTerms::query()->where('starts_on', '<>', '2026-11-01')->exists())->toBeFalse();
})->with([
    'before last month' => [fn ($test) => ($test->set)(PayBasis::Monthly, '10,000', '2026-10-31'), 'starts_on', 'Pay can start on 1 Nov 2026 at the earliest.'],
    'more than a year ahead' => [fn ($test) => ($test->set)(PayBasis::Monthly, '10,000', '2027-12-02'), 'starts_on', 'Pay can start on 1 Dec 2027 at the latest.'],
    'a salary of nothing' => [fn ($test) => ($test->set)(PayBasis::Monthly, '0', '2026-12-01'), 'amount', 'Enter the salary or the hourly rate.'],
    'an hourly rate left out' => [fn ($test) => ($test->set)(PayBasis::Hourly, null, '2026-12-01'), 'amount', 'Enter the salary or the hourly rate.'],
    'nothing to stop' => [fn ($test) => ($test->set)(PayBasis::None, null, '2026-12-01'), 'basis', 'This person isn\'t paid here yet, so there is nothing to stop.'],
    'a change partway through a month' => [function ($test) {
        ($test->set)(PayBasis::Monthly, '10,000', '2026-11-01');
        ($test->set)(PayBasis::Monthly, '12,000', '2026-12-10');
    }, 'starts_on', 'Someone already paid here changes pay on the first day of a month.'],
    'someone archived' => [function ($test) {
        $test->hana->archive();
        PayTerms::setFor($test->hana, PayBasis::Monthly, Money::of('10,000'), CarbonImmutable::parse('2026-12-01'), false, false, $test->owner);
    }, 'staff_id', 'This staff member is archived.'],
]);

it('lets owners and accountants see pay, and set it for anyone but themselves and owners', function () {
    $atMain = fn (StaffRole $role): Staff => tap(Staff::factory()->for($this->gym)->create(['role' => $role]))->assignToBranches($this->main);
    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant]);
    $mainAccountant = $atMain(StaffRole::Accountant);
    $mainTrainer = $atMain(StaffRole::Trainer);
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $can = function (Staff $as, string $ability, ?Staff $person = null): bool {
        app(CurrentStaff::class)->set($as);

        return Gate::forUser($as->user)->allows($ability, $person === null ? PayTerms::class : [PayTerms::class, $person]);
    };

    expect($can($this->owner, 'setPay', $this->owner))->toBeTrue()
        ->and($can($this->owner, 'changePaySettings'))->toBeTrue()
        ->and($can($accountant, 'seePayOf', $this->owner))->toBeTrue()
        ->and($can($accountant, 'setPay', $this->hana))->toBeTrue()
        ->and($can($accountant, 'setPay', $manager))->toBeTrue()
        ->and($can($accountant, 'setPay', $this->owner))->toBeFalse()
        ->and($can($accountant, 'setPay', $accountant))->toBeFalse()
        ->and($can($accountant, 'changePaySettings'))->toBeFalse()
        ->and($can($mainAccountant, 'setPay', $mainTrainer))->toBeTrue()
        ->and($can($mainAccountant, 'seePayOf', $this->hana))->toBeFalse('Hana works at every branch')
        ->and($can($manager, 'seePay'))->toBeFalse()
        ->and($can($manager, 'setPay', $mainTrainer))->toBeFalse()
        ->and($can($this->hana, 'seePay'))->toBeFalse();
});

it('starts every gym without tax or pension, and logs what its owners change', function () {
    $settings = PaySettings::of($this->gym);
    expect([$settings->takes_tax, $settings->takes_pension, $settings->extra_hours_percent])->toBe([false, false, 150]);

    $settings->set(true, false, 125);

    expect(PaySettings::of($this->gym)->only(['takes_tax', 'takes_pension', 'extra_hours_percent']))->toBe(['takes_tax' => true, 'takes_pension' => false, 'extra_hours_percent' => 125])
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::PaySettingsSet)->sole()))->toBe('Income tax: taken. Pension: not taken. Extra hours at 125%');
});
