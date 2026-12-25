<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\HoursWorked;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Domains\Shifts\Standings\StaffHours;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    ClockInScreen::setUp($this->main, 'Tablet', $this->hana)[0]->forceFill(['created_at' => '2026-11-01'])->save();
    $this->at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa')->utc();
    $this->shift = fn (string $day, string $from, string $until, ?Staff $staff = null): Shift => Shift::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => $this->main->id, 'day' => $day,
        'starts_at' => ($this->at)("{$day} {$from}"), 'ends_at' => ($this->at)("{$day} {$until}"),
    ]);
    $this->in = fn (string $from, ?string $until, ?Branch $branch = null): ClockIn => ClockIn::factory()->create([
        'staff_id' => $this->hana->id, 'branch_id' => ($branch ?? $this->main)->id, 'clocked_in_at' => ($this->at)($from), 'clocked_out_at' => $until === null ? null : ($this->at)($until),
    ]);
    $this->hours = fn (?array $branchIds = null): array => StaffHours::between($this->gym, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), $branchIds, CarbonImmutable::now());
});

it('adds up a month: what was planned, worked, extra, late, left early, missed and to check', function () {
    ($this->shift)('2026-12-01', '06:00', '14:00');
    ($this->in)('2026-12-01 06:20', '2026-12-01 10:00');
    ($this->in)('2026-12-01 10:30', '2026-12-01 13:30');
    ($this->shift)('2026-12-02', '06:00', '14:00');
    ($this->shift)('2026-12-03', '06:00', '14:00');
    ($this->in)('2026-12-03 05:58', null)->closeForThem(($this->at)('2026-12-03 14:00'), CarbonImmutable::now());
    // Extra: at another branch, with no shift there.
    ($this->in)('2026-12-04 08:00', '2026-12-04 10:15', $this->bole);
    // None of these count: another month, still in, removed, off the rota, still to come.
    ($this->in)('2026-11-30 23:00', '2026-12-01 01:00');
    ($this->in)('2026-12-31 11:00', null);
    ($this->in)('2026-12-10 08:00', '2026-12-10 09:00')->forceFill(['removed_at' => now()])->save();
    ($this->shift)('2026-12-05', '06:00', '14:00')->forceFill(['taken_off_at' => now(), 'changed_at' => now(), 'changed_by_staff_id' => $this->selam->id])->save();
    ($this->shift)('2026-12-31', '11:00', '15:00');
    ($this->shift)('2026-12-02', '06:00', '07:00', $this->selam);

    expect(($this->hours)()[$this->hana->id])->toEqual(new HoursWorked(
        shifts: 3,
        plannedMinutes: 24 * 60,
        workedMinutes: 220 + 180 + 482 + 135,
        extraMinutes: 135,
        timesLate: 1,
        lateMinutes: 20,
        timesLeftEarly: 1,
        earlyMinutes: 30,
        missed: 1,
        toCheck: 1,
        missedMinutes: 8 * 60,
    ))
        ->and(($this->hours)()[$this->selam->id])->toEqual(new HoursWorked(shifts: 1, plannedMinutes: 60, missed: 1, missedMinutes: 60))
        ->and(($this->hours)([$this->bole->id]))->toEqual([$this->hana->id => new HoursWorked(workedMinutes: 135, extraMinutes: 135)]);
});

it('knows the shift each clock-in was for', function () {
    $morning = ($this->shift)('2026-12-01', '06:00', '10:00');
    $evening = ($this->shift)('2026-12-01', '16:00', '20:00');
    $clockIns = collect([
        'early' => ($this->in)('2026-12-01 04:00', '2026-12-01 04:30'),
        'too early' => ($this->in)('2026-12-01 03:00', '2026-12-01 03:30'),
        'back after a break' => ($this->in)('2026-12-01 08:00', '2026-12-01 10:30'),
        'after it' => ($this->in)('2026-12-01 11:00', '2026-12-01 12:00'),
        'at another branch' => ($this->in)('2026-12-01 16:00', '2026-12-01 17:00', $this->bole),
        'straight through' => ($this->in)('2026-12-01 17:30', '2026-12-01 21:00'),
    ]);
    $shifts = ShiftStandings::shiftsOf($clockIns->values(), CarbonImmutable::now());

    expect($clockIns->map(fn (ClockIn $clockIn): ?int => $shifts[$clockIn->id]?->id)->all())->toBe([
        'early' => $morning->id,
        'too early' => null,
        'back after a break' => $morning->id,
        'after it' => null,
        'at another branch' => null,
        'straight through' => $evening->id,
    ]);
});
