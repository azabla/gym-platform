<?php

declare(strict_types=1);

use App\Domains\Payroll\Statutory\DatedTable;
use App\Domains\Payroll\Statutory\IncomeTax;
use App\Domains\Payroll\Statutory\Pension;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/*
 * Ethiopia's tax bands and pension rates (ADR 0080). The expected tax is
 * worked out by hand from the published bands, not from the code.
 */

it('taxes each part of the pay at its band\'s rate', function (string $pay, string $tax) {
    expect(IncomeTax::on(Money::of($pay), CarbonImmutable::parse('2026-12-01'))->toDecimal())->toBe($tax);
})->with([
    'nothing' => ['0', '0.00'],
    'the exempt part' => ['2,000', '0.00'],
    'one birr over it' => ['2,001', '0.15'],
    'the end of the 15% band' => ['4,000', '300.00'],
    'one birr into the 20% band' => ['4,001', '300.20'],
    'the end of the 20% band' => ['7,000', '900.00'],
    'one birr into the 25% band' => ['7,001', '900.25'],
    'the end of the 25% band' => ['10,000', '1650.00'],
    'one birr into the 30% band' => ['10,001', '1650.30'],
    'the end of the 30% band' => ['14,000', '2850.00'],
    'one birr into the 35% band' => ['14,001', '2850.35'],
    'well past them all' => ['30,000', '8450.00'],
    'a part of a birr' => ['4,000.55', '300.11'],
]);

it('takes 7% of normal pay for pension, and 11% from the gym', function () {
    $pension = Pension::on(Money::of('10,000'), CarbonImmutable::parse('2026-12-01'));

    expect($pension['person']->toDecimal())->toBe('700.00')
        ->and($pension['gym']->toDecimal())->toBe('1100.00');
});

it('uses the rates in force in the month, so a change leaves past months alone', function (string $month, string $rates) {
    expect(DatedTable::inMonth(['2025-07' => 'old', '2027-01' => 'new'], CarbonImmutable::parse($month)))->toBe($rates);
})->with([
    'before any' => ['2024-01-01', 'old'],
    'the last month of the old' => ['2026-12-01', 'old'],
    'the first of the new' => ['2027-01-01', 'new'],
    'long after' => ['2030-05-01', 'new'],
]);
