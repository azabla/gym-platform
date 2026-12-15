<?php

declare(strict_types=1);

use App\Domains\Shared\Repeats\Repetition;
use Carbon\CarbonImmutable;

function addis(string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, 'Africa/Addis_Ababa');
}

function nextRun(Repetition $repetition, string $after): ?string
{
    return $repetition->nextAfter(addis($after))?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i');
}

it('comes on the day of each month at the time, where the gym is', function () {
    $monthly = new Repetition('monthly', 1, '09:00', 'Africa/Addis_Ababa', '2026-12-12');

    expect(nextRun($monthly, '2026-12-12 10:00'))->toBe('2027-01-01 09:00')
        ->and(nextRun($monthly, '2027-01-01 08:59'))->toBe('2027-01-01 09:00')
        ->and(nextRun($monthly, '2027-01-01 09:00'))->toBe('2027-02-01 09:00')
        ->and($monthly->nextAfter(addis('2026-12-12 10:00'))?->utc()->format('H:i'))->toBe('06:00');
});

it('comes each week on the weekday, from its first day until its last', function () {
    $mondays = new Repetition('weekly', 1, '18:30', 'Africa/Addis_Ababa', '2026-12-16', '2027-01-04');

    expect(nextRun($mondays, '2026-12-12 10:00'))->toBe('2026-12-21 18:30', 'the first Monday from the 16th')
        ->and(nextRun($mondays, '2026-12-21 18:30'))->toBe('2026-12-28 18:30')
        ->and(nextRun($mondays, '2026-12-28 19:00'))->toBe('2027-01-04 18:30')
        ->and(nextRun($mondays, '2027-01-04 18:30'))->toBeNull();

    $today = new Repetition('weekly', 6, '12:00', 'Africa/Addis_Ababa', '2026-12-12');
    expect(nextRun($today, '2026-12-12 10:00'))->toBe('2026-12-12 12:00', 'a Saturday, later today');
});

it('refuses a day it wouldn\'t come every month, a weekday past 7, a bad time and an end before the start', function (array $arguments) {
    new Repetition(...$arguments);
})->throws(InvalidArgumentException::class)->with([
    'day 31' => [['monthly', 31, '09:00', 'UTC', '2026-12-01']],
    'weekday 8' => [['weekly', 8, '09:00', 'UTC', '2026-12-01']],
    'daily' => [['daily', 1, '09:00', 'UTC', '2026-12-01']],
    'a bad time' => [['monthly', 1, '25:00', 'UTC', '2026-12-01']],
    'ends first' => [['monthly', 1, '09:00', 'UTC', '2026-12-01', '2026-11-30']],
]);
