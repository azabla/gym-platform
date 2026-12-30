<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\MonthPayLine;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Payroll\Sheets\SheetLine;
use App\Domains\Payroll\Sheets\Suggestion;
use App\Domains\Shared\Money\Money;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;

/*
 * Working out a month's pay (ADR 0080). November 2026 has 30 days, and Hana's
 * rota in it is ten shifts of eight hours, so with a salary of 8,000 birr an
 * hour is worth 100.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    ClockInScreen::setUp($this->main, 'Tablet', $this->owner)[0]->forceFill(['created_at' => '2026-10-01'])->save();
    $this->november = CarbonImmutable::parse('2026-11-01');
    $this->december = CarbonImmutable::parse('2026-12-01');

    $this->at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa')->utc();
    $this->shift = fn (string $day, ?Staff $staff = null): Shift => Shift::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => $this->main->id, 'day' => $day,
        'starts_at' => ($this->at)("{$day} 08:00"), 'ends_at' => ($this->at)("{$day} 16:00"),
    ]);
    $this->in = fn (string $day, string $from = '08:00', string $until = '16:00'): ClockIn => ClockIn::factory()->create([
        'staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'clocked_in_at' => ($this->at)("{$day} {$from}"), 'clocked_out_at' => ($this->at)("{$day} {$until}"),
    ]);
    // Ten shifts from 2 November, all worked but for those left out.
    $this->tenShifts = function (int ...$missed): void {
        foreach (range(2, 11) as $day) {
            $date = sprintf('2026-11-%02d', $day);
            ($this->shift)($date);

            if (! in_array($day, $missed, true)) {
                ($this->in)($date);
            }
        }
    };
    // A session on the day that earned the trainer the amount, marked now.
    $this->session = function (Staff $trainer, string $day, string $earned): TrainingSession {
        $pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch')->create())->create(['trainer_staff_id' => $trainer->id, 'branch_id' => $this->main->id]);

        return TrainingSession::factory()->status(TrainingSessionStatus::Done)->create(['training_pack_id' => $pack->id, 'starts_at' => ($this->at)("{$day} 09:00"), 'marked_at' => now(), 'earned_minor' => Money::of($earned)->minor, 'currency' => 'ETB']);
    };
    $this->pays = fn (PayBasis $basis, ?string $amount, string $from = '2026-11-01', ?Staff $staff = null): PayTerms => PayTerms::setFor($staff ?? $this->hana, $basis, $amount === null ? null : Money::of($amount), CarbonImmutable::parse($from), false, false, $this->owner);
    $this->sheet = fn (?CarbonImmutable $month = null, ?Staff $staff = null): ?PaySheet => app(PaySheets::class)->for(($staff ?? $this->hana)->refresh(), $month ?? $this->november, CarbonImmutable::now());
    // Each line that counts, such as "salary 8000.00".
    $this->lines = fn (?CarbonImmutable $month = null, ?Staff $staff = null): array => array_map(fn (SheetLine $line): string => $line->kind->value.' '.$line->amount->toDecimal(), ($this->sheet)($month, $staff)->lines);
    // Each suggestion nobody decided yet.
    $this->undecided = fn (?CarbonImmutable $month = null): array => array_map(fn (Suggestion $suggestion): string => $suggestion->kind->value.' '.$suggestion->amount->toDecimal(), ($this->sheet)($month)->undecided());
    $this->approve = fn (?CarbonImmutable $month = null, bool $inWriting = false): MonthPay => MonthPay::approve($this->hana, $month ?? $this->november, ($this->sheet)($month)->net(), $inWriting, $this->owner);
    $this->refusal = function (Closure $try): string {
        try {
            $try();
        } catch (PayRefused $refusal) {
            return "{$refusal->field}: {$refusal->getMessage()}";
        }

        return 'not refused';
    };
});

it('pays a salary for the days of the month someone was here', function () {
    ($this->pays)(PayBasis::Monthly, '9,000', '2026-11-11');
    expect(($this->lines)())->toBe(['salary 6000.00'])
        ->and(($this->sheet)()->lines[0]->details)->toBe(['days' => 20, 'of_days' => 30])
        ->and(($this->lines)($this->december))->toBe(['salary 9000.00'])
        ->and(($this->sheet)(CarbonImmutable::parse('2026-10-01')))->toBeNull();

    // Left on 20 November, late in the evening, so that day counts.
    $this->hana->forceFill(['deleted_at' => ($this->at)('2026-11-20 23:30')])->save();
    expect(($this->lines)())->toBe(['salary 3000.00']);
});

it('pays an hourly rate for the hours clocked in from the day it starts, with sessions on top', function () {
    $trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->hana = $trainer;
    ($this->pays)(PayBasis::Hourly, '90', '2026-11-03');
    ($this->in)('2026-11-02');
    ($this->in)('2026-11-03', '08:00', '12:20');
    ($this->in)('2026-11-30', '08:00', '10:00');
    ($this->in)('2026-12-01');
    ($this->session)($trainer, '2026-11-01', '250');
    ($this->session)($trainer, '2026-11-30', '300');
    ($this->session)($trainer, '2026-12-01', '400');

    expect(($this->lines)())->toBe(['hours 570.00', 'sessions 550.00'])
        ->and(($this->sheet)()->net()->toDecimal())->toBe('1120.00')
        ->and(($this->undecided)())->toBe([]);
});

it('only suggests what missed shifts, lateness and extra hours come to, until a person decides', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->tenShifts)(3, 4);
    ClockIn::query()->where('clocked_in_at', ($this->at)('2026-11-05 08:00'))->update(['clocked_in_at' => ($this->at)('2026-11-05 08:30')]);
    ($this->in)('2026-11-20', '10:00', '12:00');

    expect(($this->undecided)())->toBe(['extra_hours 300.00', 'missed -1600.00', 'late -50.00'])
        ->and(($this->lines)())->toBe(['salary 8000.00'])
        ->and(($this->sheet)()->suggestionOf(PayLineKind::Missed)->details)->toBe(['shifts' => 2, 'minutes' => 960, 'rota_minutes' => 4800]);

    MonthPay::decide($this->hana, $this->november, PayLineKind::Missed, Money::of('800'), $this->owner, 'One was agreed.');
    MonthPay::decide($this->hana, $this->november, PayLineKind::Late, Money::zero(), $this->owner);

    expect(($this->undecided)())->toBe(['extra_hours 300.00'])
        ->and(($this->lines)())->toBe(['salary 8000.00', 'missed -800.00'])
        ->and(MonthPay::acceptAll($this->hana, $this->november, $this->owner))->toBe(1)
        ->and(($this->lines)())->toBe(['salary 8000.00', 'extra_hours 300.00', 'missed -800.00'])
        ->and(($this->sheet)()->net()->toDecimal())->toBe('7500.00');

    // One of the two shifts turns out to have been worked, so the amount is suggested again.
    ($this->in)('2026-11-03');
    expect(($this->undecided)())->toBe(['missed -800.00'])
        ->and(($this->sheet)()->suggestionOf(PayLineKind::Missed)->changedSinceDecided)->toBeTrue()
        ->and(($this->lines)())->toBe(['salary 8000.00', 'extra_hours 300.00']);
});

it('values an hour over the whole rota, days off included, and suggests nothing without one', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->in)('2026-11-20');
    expect(($this->undecided)())->toBe([]);

    ($this->tenShifts)(3);
    $timeOff = StaffTimeOff::query()->forceCreate(['organization_id' => $this->gym->id, 'staff_id' => $this->hana->id, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-11', 'added_by_staff_id' => $this->owner->id]);
    Shift::query()->whereIn('day', ['2026-11-10', '2026-11-11'])->update(['taken_off_at' => now(), 'staff_time_off_id' => $timeOff->id]);
    PaySettings::of($this->gym)->set(false, false, 100);

    expect(($this->sheet)()->suggestionOf(PayLineKind::Missed)->amount->toDecimal())->toBe('-800.00');
});

it('adds and takes off amounts with a reason, and takes one away again', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    $bonus = MonthPay::addLine($this->hana, $this->november, PayLineKind::Addition, Money::of('500'), 'Holiday bonus', true, $this->owner);
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('200'), 'Lost key', true, $this->owner);

    expect(($this->lines)())->toBe(['salary 8000.00', 'addition 500.00', 'deduction -200.00'])
        ->and(array_map(fn (SheetLine $line): bool => $line->isTaxed, ($this->sheet)()->lines))->toBe([true, true, false]);

    MonthPay::removeLine($bonus);
    expect(($this->lines)())->toBe(['salary 8000.00', 'deduction -200.00'])
        ->and(($this->refusal)(fn () => MonthPay::addLine($this->hana, $this->november, PayLineKind::Addition, Money::of('500'), ' ', true, $this->owner)))->toBe('reason: Say why.')
        ->and(($this->refusal)(fn () => MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::zero(), 'Key', true, $this->owner)))->toBe('amount: Enter an amount above zero.')
        ->and(($this->refusal)(fn () => MonthPay::decide($this->hana, $this->november, PayLineKind::Missed, Money::of('10'), $this->owner)))->toBe('kind: Nothing is suggested for this any more.');
});

it('fixes what was approved, and suggests what changed afterwards in the next month', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->tenShifts)(3);
    MonthPay::acceptAll($this->hana, $this->november, $this->owner);
    expect(($this->undecided)($this->december))->toBe([], 'nothing to carry while November is open');
    $approved = ($this->approve)();

    expect($approved->status())->toBe(MonthPayStatus::Approved)
        ->and(($this->undecided)($this->december))->toBe([]);

    // They were in on the 3rd after all, and came in for two hours more.
    ($this->in)('2026-11-03');
    ($this->in)('2026-11-21', '10:00', '12:00');

    expect(($this->lines)())->toBe(['salary 8000.00', 'missed -800.00'])
        ->and(($this->sheet)()->net()->toDecimal())->toBe('7200.00')
        ->and(($this->undecided)($this->december))->toBe(['carried 1100.00'])
        ->and(($this->sheet)($this->december)->suggestionOf(PayLineKind::Carried)->details)->toBe(['month' => '2026-11-01', 'sessions' => 0, 'extra_minutes' => 120, 'missed_minutes' => -480, 'normal_minor' => 80_000]);

    MonthPay::acceptAll($this->hana, $this->december, $this->owner);
    expect(($this->sheet)($this->december)->net()->toDecimal())->toBe('9100.00')
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::PayApproved)->sole()))->toBe('Hana Girma\'s pay for Nov 2026 approved: 7,200.00 ETB (8,000.00 ETB less 800.00 ETB)');
});

it('doesn\'t give back what was never taken off', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->tenShifts)(3);
    MonthPay::decide($this->hana, $this->november, PayLineKind::Missed, Money::zero(), $this->owner);
    ($this->approve)();
    ($this->in)('2026-11-03');

    expect(($this->undecided)($this->december))->toBe([]);
});

it('pays a month before it ends, and carries its last days into the next', function () {
    $this->travelTo(($this->at)('2026-11-25 18:00'));
    ($this->pays)(PayBasis::Hourly, '100');
    ($this->in)('2026-11-24');
    $trainer = $this->hana;
    ($this->session)($trainer, '2026-11-24', '250');
    ($this->approve)();

    $this->travelTo(($this->at)('2026-12-02 10:00'));
    ($this->in)('2026-11-27', '08:00', '12:00');
    ($this->session)($trainer, '2026-11-28', '300');

    expect(($this->lines)())->toBe(['hours 800.00', 'sessions 250.00'])
        ->and(($this->undecided)($this->december))->toBe(['carried 700.00']);
});

it('refuses to approve what it can\'t, or what changed since the owner looked', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->tenShifts)(3);
    $approve = fn (string $seen, bool $inWriting = false): string => ($this->refusal)(fn () => MonthPay::approve($this->hana, $this->november, Money::of($seen), $inWriting, $this->owner));

    expect($approve('7,200'))->toBe('net: The pay changed while you looked at it: it is now 8,000.00 ETB. Check it again.');

    $uniform = MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('2,700'), 'Uniform', false, $this->owner);
    expect($approve('5,300'))->toBe('agreed_in_writing: The gym takes more than a third of the pay off. That needs the person\'s agreement in writing.')
        ->and($approve('5,300', true))->toBe('not refused')
        ->and($approve('5,300', true))->toBe('month: This pay is approved, so it can\'t change. An owner can send it back.')
        ->and(($this->refusal)(fn () => MonthPay::removeLine($uniform)))->toStartWith('month: This pay is approved')
        ->and(($this->refusal)(fn () => MonthPay::decide($this->hana, $this->november, PayLineKind::Missed, Money::of('1'), $this->owner)))->toStartWith('month: This pay is approved')
        ->and(ActivityRecord::query()->where('action', ActivityAction::PayApproved)->sole()->flagged)->toBeTrue();
});

it('refuses pay that comes to nothing or less, a month to come, and someone not paid here', function () {
    ($this->pays)(PayBasis::Sessions, null);
    $try = fn (?CarbonImmutable $month = null, string $seen = '0'): string => ($this->refusal)(fn () => MonthPay::approve($this->hana, $month ?? $this->november, Money::of($seen), true, $this->owner));

    expect($try())->toBe('net: There is nothing to pay for this month.');
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('100'), 'Key', false, $this->owner);

    expect($try(seen: '-100'))->toBe('net: More is taken off than the pay comes to. Leave some of it for next month.')
        ->and($try(CarbonImmutable::parse('2027-01-01')))->toBe('month: This month hasn\'t started yet.')
        ->and($try(CarbonImmutable::parse('2026-10-01')))->toBe('staff_id: This person isn\'t paid here that month. Set their pay first.');
});

it('goes from preparing to waiting to approved, and back when an owner sends it back', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->tenShifts)(3, 4);
    MonthPay::decide($this->hana, $this->november, PayLineKind::Missed, Money::of('100'), $this->owner);
    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Preparing);

    $pay = MonthPay::send($this->hana, $this->november, $this->owner);
    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Waiting);

    $pay = ($this->approve)();
    expect($pay->lines()->pluck('kind')->all())->toEqualCanonicalizing([PayLineKind::Missed, PayLineKind::Salary]);

    $pay->sendBack($this->owner, 'Wrong salary.');
    ($this->pays)(PayBasis::Monthly, '9,000');

    expect(($this->sheet)()->status)->toBe(MonthPayStatus::Preparing)
        // The salary changed what the shifts are worth, so that is to be decided again.
        ->and(($this->lines)())->toBe(['salary 9000.00'])
        ->and(($this->refusal)(fn () => $pay->sendBack($this->owner, 'Again')))->toBe('month: This pay is still being prepared.')
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::PaySentBack)->sole()))->toBe('Hana Girma\'s pay of 7,900.00 ETB for Nov 2026 sent back: Wrong salary.');
});

it('keeps what someone is paid in a month that is approved', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->approve)();

    expect(($this->refusal)(fn () => ($this->pays)(PayBasis::Monthly, '9,000')))->toBe('starts_on: A month this would change is approved already. Start from a later one, or have it sent back first.');

    ($this->pays)(PayBasis::Monthly, '9,000', '2026-12-01');
    expect(($this->lines)())->toBe(['salary 8000.00'])
        ->and(($this->lines)($this->december))->toBe(['salary 9000.00']);
});

it('lists who is paid in a month, those left before it out, and who has no pay set', function () {
    $bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $named = function (string $name, ?Branch $only = null): Staff {
        $staff = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
        $staff->user->update(['name' => $name]);

        return tap($staff, fn (Staff $staff) => $only === null ? null : $staff->assignToBranches($only));
    };
    $this->owner->user->update(['name' => 'Almaz']);
    [$left, $gone, $atMain, $atBole, $unset] = [$named('Left in November'), $named('Gone in October'), $named('Main only', $this->main), $named('Bole only', $bole), $named('No pay set', $this->main)];

    foreach ([$this->hana, $left, $gone, $atMain, $atBole] as $person) {
        ($this->pays)(PayBasis::Monthly, '8,000', staff: $person);
    }

    $left->forceFill(['deleted_at' => ($this->at)('2026-11-01 00:30')])->save();
    $gone->forceFill(['deleted_at' => ($this->at)('2026-10-31 23:30')])->save();
    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant]);
    $accountant->assignToBranches($this->main);
    $accountant->user->update(['name' => 'The accountant']);
    $names = fn ($people): array => $people->map(fn (Staff $person): string => $person->user->name)->all();

    expect($names(MonthPay::people($this->gym, $this->november, $this->owner)))->toBe(['Bole only', 'Hana Girma', 'Left in November', 'Main only'])
        ->and($names(MonthPay::people($this->gym, $this->december, $this->owner)))->toBe(['Bole only', 'Hana Girma', 'Main only'])
        ->and($names(MonthPay::people($this->gym, $this->november, $accountant)))->toBe(['Main only'])
        ->and($names(MonthPay::withoutPaySet($this->gym, $this->november, $accountant)))->toBe(['No pay set', 'The accountant'])
        ->and($unset->exists)->toBeTrue()
        ->and(MonthPayLine::query()->count())->toBe(0);
});

it('takes income tax and pension only when the gym and the person\'s pay both say so', function (array $gym, array $person, array $lines) {
    PaySettings::of($this->gym)->set($gym[0], $gym[1], 150);
    PayTerms::setFor($this->hana, PayBasis::Monthly, Money::of('10,000'), $this->november, $person[0], $person[1], $this->owner);

    expect(($this->lines)())->toBe($lines);
})->with([
    'both' => [[true, true], [true, true], ['salary 10000.00', 'income_tax -1650.00', 'pension -700.00']],
    'only tax for the person' => [[true, true], [true, false], ['salary 10000.00', 'income_tax -1650.00']],
    'only pension for the gym' => [[false, true], [true, true], ['salary 10000.00', 'pension -700.00']],
    'neither for the gym' => [[false, false], [true, true], ['salary 10000.00']],
]);

it('taxes sessions, extra hours and taxed additions, and takes pension on normal hours only', function () {
    PaySettings::of($this->gym)->set(true, true, 150);
    PayTerms::setFor($this->hana, PayBasis::Monthly, Money::of('8,000'), $this->november, true, true, $this->owner);
    ($this->tenShifts)(3);
    ($this->in)('2026-11-20', '10:00', '12:00');
    ($this->session)($this->hana, '2026-11-05', '1,000');
    MonthPay::acceptAll($this->hana, $this->november, $this->owner);
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Addition, Money::of('500'), 'Bonus', true, $this->owner);
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Addition, Money::of('600'), 'Taxi money paid back', false, $this->owner);
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('100'), 'Lost key', false, $this->owner);

    // Taxed: 8,000 + 1,000 + 300 + 500 - 800 = 9,000, so 1,400. Pension: 7% of 7,200.
    $sheet = ($this->sheet)();
    expect(($this->lines)())->toBe(['salary 8000.00', 'sessions 1000.00', 'extra_hours 300.00', 'addition 500.00', 'addition 600.00', 'missed -800.00', 'deduction -100.00', 'income_tax -1400.00', 'pension -504.00'])
        ->and($sheet->net()->toDecimal())->toBe('7596.00')
        ->and($sheet->takenOffByTheGym()->toDecimal())->toBe('900.00')
        ->and(array_map(fn (Money $owed): string => $owed->toDecimal(), $sheet->owedToTheAuthorities()))->toBe(['tax' => '1400.00', 'pension' => '504.00', 'gym_pension' => '792.00']);

    // Fixed once approved, whatever the gym turns off afterwards.
    ($this->approve)();
    PaySettings::of($this->gym)->set(false, false, 150);
    expect(($this->sheet)()->net()->toDecimal())->toBe('7596.00');
});

it('takes pension on hours carried from the month before, not on sessions carried with them', function () {
    $this->travelTo(($this->at)('2026-11-25 18:00'));
    PaySettings::of($this->gym)->set(false, true, 150);
    PayTerms::setFor($this->hana, PayBasis::Hourly, Money::of('100'), $this->november, false, true, $this->owner);
    ($this->in)('2026-11-24');
    ($this->approve)();
    $this->travelTo(($this->at)('2026-12-02 10:00'));
    ($this->in)('2026-11-27', '08:00', '12:00');
    ($this->session)($this->hana, '2026-11-28', '300');
    MonthPay::acceptAll($this->hana, $this->december, $this->owner);

    expect(($this->lines)($this->december))->toBe(['hours 0.00', 'carried 700.00', 'pension -28.00']);
});

it('suggests taking off unpaid leave once, not also as missed, and values an hour by the whole rota', function (string $given, int $shifts, string $unpaid, int $missed) {
    ($this->pays)(PayBasis::Monthly, '8,000');
    $this->travelTo(CarbonImmutable::parse('2026-11-01 10:00', 'Africa/Addis_Ababa'));
    StaffHour::setFor($this->hana, array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $this->main->id, 'starts_at' => '08:00', 'ends_at' => '16:00'], [1, 2, 3, 4, 5]), $this->owner, CarbonImmutable::now());
    $give = fn (string $from, string $until, LeaveKind $kind) => StaffTimeOff::add($this->hana, CarbonImmutable::parse($from), CarbonImmutable::parse($until), null, $this->owner, CarbonImmutable::now(), $kind);
    $this->travelTo(CarbonImmutable::parse($given, 'Africa/Addis_Ababa'));
    $give('2026-11-09', '2026-11-10', LeaveKind::Unpaid);
    $give('2026-11-11', '2026-11-11', LeaveKind::Annual);
    $facts = app(PaySheets::class)->for($this->hana, $this->november, CarbonImmutable::now())->facts->hours;

    expect([$facts->rotaMinutes, $facts->unpaidDays, $facts->unpaidMinutes])->toBe([$shifts * 480, 2, 960])
        ->and(($this->sheet)()->suggestionOf(PayLineKind::Unpaid)->amount->toDecimal())->toBe($unpaid)
        ->and($facts->missedShifts)->toBe($missed);
})->with([
    // Shifts are made four weeks ahead: up to the 28th, then all month.
    'in advance' => ['2026-11-01 11:00', 20, '-800.00', 0],
    'afterwards' => ['2026-11-12 10:00', 21, '-761.90', 5],
]);

it('carries unpaid leave recorded after the month was approved', function () {
    ($this->pays)(PayBasis::Monthly, '8,000');
    ($this->tenShifts)(3);
    // It was agreed to let the missed shift pass.
    MonthPay::decide($this->hana, $this->november, PayLineKind::Missed, Money::zero(), $this->owner);
    ($this->approve)();
    StaffTimeOff::add($this->hana, CarbonImmutable::parse('2026-11-03'), CarbonImmutable::parse('2026-11-03'), null, $this->owner, CarbonImmutable::now(), LeaveKind::Unpaid);

    expect(($this->lines)())->toBe(['salary 8000.00'])
        ->and(($this->undecided)($this->december))->toBe(['carried -800.00']);
});
