<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\AnnouncedHoliday;
use App\Domains\Shared\EthiopianCalendar\Holiday;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use Carbon\CarbonImmutable;

it('gives the worked-out holidays with the Islamic ones as announced, seeded to 2030 and corrected by admins', function () {
    $names = fn (): array => array_map(
        fn (Holiday $holiday): string => "{$holiday->date} {$holiday->holiday->value}",
        AnnouncedHoliday::holidaysBetween(CarbonImmutable::parse('2027-03-01'), CarbonImmutable::parse('2027-05-31')),
    );

    expect($names())->toContain('2027-03-10 eid_al_fitr', '2027-05-17 eid_al_adha', '2027-05-02 fasika');

    AnnouncedHoliday::query()->where('holiday', PublicHoliday::EidAlFitr)->whereYear('date', 2027)->sole()->update(['date' => '2027-03-09']);

    expect($names())->toContain('2027-03-09 eid_al_fitr')->not->toContain('2027-03-10 eid_al_fitr');
});
