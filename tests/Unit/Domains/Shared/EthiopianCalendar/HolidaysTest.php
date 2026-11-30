<?php

declare(strict_types=1);

use App\Domains\Shared\EthiopianCalendar\Holiday;
use App\Domains\Shared\EthiopianCalendar\Holidays;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;

it('works out Fasika by the Orthodox Easter rule', function (int $year, string $fasika) {
    expect(Holidays::fasika($year))->toBe($fasika);
})->with([
    [2024, '2024-05-05'],
    [2025, '2025-04-20'],
    [2026, '2026-04-12'],
    [2027, '2027-05-02'],
    [2028, '2028-04-16'],
]);

it('gives a year\'s holidays on their days, by date', function () {
    $holidays = array_map(
        fn (Holiday $holiday): string => "{$holiday->date} {$holiday->holiday->value}",
        Holidays::between('2027-01-01', '2027-12-31'),
    );

    expect($holidays)->toBe([
        '2027-01-07 genna',
        '2027-01-19 timket',
        '2027-03-02 adwa',
        '2027-04-30 siklet',
        '2027-05-01 labour_day',
        '2027-05-02 fasika',
        '2027-05-05 patriots_victory',
        '2027-05-28 derg_downfall',
        '2027-09-12 enkutatash',
        '2027-09-28 meskel',
    ]);
});

it('moves Enkutatash, Meskel and Timket a day after an Ethiopian leap year, and takes in the announced holidays', function () {
    $holidays = Holidays::between('2027-09-01', '2028-01-31', [new Holiday(PublicHoliday::Mawlid, '2027-08-15'), new Holiday(PublicHoliday::EidAlFitr, '2028-01-10')]);
    $byName = array_column(array_map(fn (Holiday $holiday): array => [$holiday->holiday->value, $holiday->date], $holidays), 1, 0);

    // Ethiopian year 2019 is a leap year, so 2020 starts on 12 September 2027 and Timket moves to the 20th.
    expect($byName)->toBe([
        'enkutatash' => '2027-09-12',
        'meskel' => '2027-09-28',
        'genna' => '2028-01-07',
        'eid_al_fitr' => '2028-01-10',
        'timket' => '2028-01-20',
    ])->and(PublicHoliday::Mawlid->isAnnounced())->toBeTrue()
        ->and(PublicHoliday::Fasika->isAnnounced())->toBeFalse();
});
