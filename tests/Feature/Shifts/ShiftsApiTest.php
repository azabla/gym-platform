<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSettings;
use App\Domains\Shifts\Models\StaffTimeOff;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    // Wednesday, twenty minutes into the morning shift.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 06:20', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->hana->assignToBranches($this->main);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    [$this->screen] = ClockInScreen::setUp($this->main, 'Tablet', $owner);
    $this->screen->forceFill(['created_at' => '2026-12-01'])->save();
    $this->at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa');
    $this->shift = fn (string $day, string $from, string $until, ?Staff $staff = null): Shift => Shift::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => $this->main->id, 'day' => $day,
        'starts_at' => ($this->at)("{$day} {$from}")->utc(), 'ends_at' => ($this->at)("{$day} {$until}")->utc(),
    ]);
    $this->clockIn = fn (string $from, ?string $until, ?Staff $staff = null, ?Branch $branch = null): ClockIn => ClockIn::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => ($branch ?? $this->main)->id,
        'clocked_in_at' => ($this->at)($from)->utc(), 'clocked_out_at' => $until === null ? null : ($this->at)($until)->utc(),
    ]);
    $this->to = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => $this->gym->slug, ...$parameters]);
});

it('gives a week of the rota with how each shift stands and who is off', function () {
    $worked = ($this->shift)('2026-12-07', '06:00', '14:00');
    ($this->clockIn)('2026-12-07 06:25', '2026-12-07 14:00');
    ($this->shift)('2026-12-08', '06:00', '14:00');
    ($this->shift)('2026-12-14', '06:00', '14:00');
    $timeOff = StaffTimeOff::add($this->hana, CarbonImmutable::parse('2026-12-11'), CarbonImmutable::parse('2026-12-12'), 'Wedding', $this->hana, CarbonImmutable::now());
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $rota = $this->getJson(($this->to)('rota.index', ['day' => '2026-12-10']))->assertOk()
        ->assertJsonPath('starts_on', '2026-12-07')
        ->assertJsonPath('ends_on', '2026-12-13')
        ->assertJsonPath('last_day', '2027-01-05');
    $hana = collect($rota->json('data'))->firstWhere('staff.id', $this->hana->id);
    expect($hana['minutes'])->toBe(960)
        ->and(array_column($hana['shifts'], 'state'))->toBe(['worked', 'missed'])
        ->and($hana['shifts'][0])->toMatchArray(['id' => $worked->id, 'starts_at' => '2026-12-07T06:00:00+03:00', 'came_at' => '2026-12-07T06:25:00+03:00', 'minutes_late' => 25])
        ->and($hana['time_off'])->toBe([['id' => $timeOff->id, 'starts_on' => '2026-12-11', 'ends_on' => '2026-12-12', 'reason' => 'Wedding', 'kind' => 'other']]);

    $this->getJson(($this->to)('rota.index', ['branch_id' => $this->bole->id]))->assertJsonValidationErrorFor('branch_id');

    // Accountants look, without the reasons; receptionists and trainers have their own shifts.
    actingAsStaff($this->gym, StaffRole::Accountant);
    $seen = $this->getJson(($this->to)('rota.index'))->assertOk();
    expect(collect($seen->json('data'))->firstWhere('staff.id', $this->hana->id)['time_off'][0]['reason'])->toBeNull();
    actingAsStaff($this->gym, StaffRole::Trainer);
    $this->getJson(($this->to)('rota.index'))->assertForbidden();
});

it('sets someone\'s week and one day, takes a shift off and undoes it, for those who manage them', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $week = [['weekday' => 4, 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00']];

    $this->putJson(($this->to)('staff.week.update', ['staff' => $this->hana->id]), ['hours' => $week])->assertOk()->assertExactJson(['data' => $week]);
    $this->getJson(($this->to)('staff.week.show', ['staff' => $this->hana->id]))->assertExactJson(['data' => $week]);
    expect(Shift::query()->where('staff_id', $this->hana->id)->count())->toBe(4);
    $this->putJson(($this->to)('staff.week.update', ['staff' => $this->hana->id]), ['hours' => [[...$week[0], 'branch_id' => $this->bole->id]]])->assertJsonValidationErrorFor('hours');

    $day = $this->putJson(($this->to)('staff.shifts.update', ['staff' => $this->hana->id]), [
        'day' => '2026-12-11', 'shifts' => [['branch_id' => $this->main->id, 'starts_at' => '22:00', 'ends_at' => '06:00']], 'note' => 'Covering for Selam',
    ])->assertOk()
        ->assertJsonPath('data.0.ends_at', '2026-12-12T06:00:00+03:00')
        ->assertJsonPath('data.0.changed', true)
        ->assertJsonPath('data.0.note', 'Covering for Selam');
    $this->putJson(($this->to)('staff.shifts.update', ['staff' => $this->hana->id]), ['day' => '2026-12-08', 'shifts' => []])->assertJsonValidationErrorFor('day');

    $this->postJson(($this->to)('shifts.undo', ['shift' => $day->json('data.0.id')]))->assertNoContent();
    expect(Shift::query()->where('staff_id', $this->hana->id)->whereDate('day', '2026-12-11')->count())->toBe(0);

    $thursday = Shift::query()->where('staff_id', $this->hana->id)->whereDate('day', '2026-12-10')->sole();
    $this->postJson(($this->to)('shifts.take-off', ['shift' => $thursday->id]), ['note' => 'Closed for cleaning'])->assertOk()->assertJsonPath('data.state', 'off');
    $this->postJson(($this->to)('shifts.take-off', ['shift' => $thursday->id]))->assertUnprocessable();

    foreach ([StaffRole::Accountant, StaffRole::Receptionist] as $role) {
        actingAsStaff($this->gym, $role);
        $this->putJson(($this->to)('staff.week.update', ['staff' => $this->hana->id]), ['hours' => []])->assertForbidden();
        $this->postJson(($this->to)('shifts.take-off', ['shift' => $thursday->id]))->assertForbidden();
    }
});

it('gives time off and removes it, and a manager can\'t excuse their own days gone by', function () {
    $manager = actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    ($this->shift)('2026-12-08', '06:00', '14:00');

    $timeOff = $this->postJson(($this->to)('staff.time-off.store', ['staff' => $this->hana->id]), ['starts_on' => '2026-12-08', 'ends_on' => '2026-12-10', 'reason' => 'Sick', 'kind' => 'sick'])
        ->assertCreated()->assertJsonPath('data.reason', 'Sick')->assertJsonPath('data.kind', 'sick');
    expect(Shift::query()->where('staff_id', $this->hana->id)->onTheRota()->count())->toBe(0);
    $this->deleteJson(($this->to)('staff-time-off.destroy', ['time_off' => $timeOff->json('data.id')]))->assertNoContent();
    expect(Shift::query()->where('staff_id', $this->hana->id)->onTheRota()->count())->toBe(1);

    $own = fn (string $day) => $this->postJson(($this->to)('staff.time-off.store', ['staff' => $manager->id]), ['starts_on' => $day, 'ends_on' => '2026-12-10']);
    $own('2026-12-08')->assertForbidden();
    $own('2026-12-09')->assertCreated();
    $missed = ($this->shift)('2026-12-08', '15:00', '20:00', $manager);
    $this->postJson(($this->to)('shifts.take-off', ['shift' => $missed->id]))->assertForbidden();
});

it('clocks a staff member in and out with the code, and shows them their own shifts and hours', function () {
    ($this->shift)('2026-12-09', '06:00', '14:00');
    ($this->shift)('2026-12-10', '06:00', '14:00');
    Sanctum::actingAs($this->hana->user);

    $this->getJson(($this->to)('clock-in.show'))->assertOk()
        ->assertJsonPath('data.clocked_in', null)
        ->assertJsonPath('data.branches', [['id' => $this->main->id, 'name' => 'Main']])
        ->assertJsonPath('data.shift.starts_at', '2026-12-09T06:00:00+03:00');
    $wrong = collect(['0000', '1111', '2222'])->first(fn (string $code): bool => ! ClockInScreen::anyShows($this->main, $code, CarbonImmutable::now()));
    $this->postJson(($this->to)('clock-in.store'), ['branch_id' => $this->main->id, 'code' => $wrong])->assertJsonValidationErrorFor('code');
    $this->postJson(($this->to)('clock-in.store'), ['branch_id' => $this->bole->id, 'code' => $wrong])->assertJsonValidationErrorFor('branch_id');
    $this->postJson(($this->to)('clock-in.store'), ['branch_id' => $this->main->id, 'code' => $this->screen->code(CarbonImmutable::now())])
        ->assertCreated()->assertJsonPath('data.clocked_in_at', '2026-12-09T06:20:00+03:00');
    $this->getJson(($this->to)('clock-in.show'))->assertJsonPath('data.clocked_in.branch.name', 'Main');

    $this->travelTo(($this->at)('2026-12-09 14:00'));
    $this->postJson(($this->to)('clock-out.store'), ['code' => $this->screen->code(CarbonImmutable::now())])->assertOk()->assertJsonPath('data.minutes', 460);
    $this->postJson(($this->to)('clock-out.store'), ['code' => '1234'])->assertJsonValidationErrorFor('code');

    $this->getJson(($this->to)('my-shifts.index'))->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.state', 'worked')
        ->assertJsonPath('data.0.minutes_late', 20)
        ->assertJsonPath('data.1.state', 'to_come');
    $this->getJson(($this->to)('my-shifts.index', ['from' => '2026-09-01']))->assertJsonValidationErrorFor('from');
    $this->getJson(($this->to)('staff-hours.mine'))->assertOk()
        ->assertJsonPath('month', '2026-12')
        ->assertJsonPath('data', ['shifts' => 1, 'planned_minutes' => 480, 'worked_minutes' => 460, 'extra_minutes' => 0, 'times_late' => 1, 'late_minutes' => 20, 'times_left_early' => 0, 'early_minutes' => 0, 'missed' => 0, 'to_check' => 0]);
});

it('shows who is in now at their branches, and who is late only to those who see the rota', function () {
    $selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $late = ($this->shift)('2026-12-09', '06:00', '13:00', $selam);
    ($this->clockIn)('2026-12-09 05:55', null);
    ($this->clockIn)('2026-12-09 05:50', null, $selam, $this->bole);

    Sanctum::actingAs($this->hana->user);
    $this->getJson(($this->to)('staff-in-now.index'))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.staff.name', 'Hana Girma')
        ->assertJsonPath('late', null);

    actingAsStaff($this->gym, StaffRole::Owner);
    $this->getJson(($this->to)('staff-in-now.index'))->assertJsonCount(2, 'data')->assertJsonPath('late.0.shift_id', $late->id);
});

it('lists times to check, corrects, records and removes them, keeping what they were', function () {
    ($this->shift)('2026-12-08', '06:00', '14:00');
    $forgotten = ($this->clockIn)('2026-12-08 06:00', null);
    $forgotten->closeForThem(($this->at)('2026-12-08 14:00')->utc(), CarbonImmutable::now());
    ($this->clockIn)('2026-12-08 06:00', '2026-12-08 07:00', Staff::factory()->for($this->gym)->create(), $this->bole);
    $manager = actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson(($this->to)('clock-ins.index', ['status' => 'to_check', 'from' => '2026-12-08', 'to' => '2026-12-08']))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $forgotten->id)
        ->assertJsonPath('data.0.to_check', true)
        ->assertJsonPath('data.0.shift.starts_at', '2026-12-08T06:00:00+03:00');

    $correct = fn (array $times) => $this->patchJson(($this->to)('clock-ins.update', ['clock_in' => $forgotten->id]), [...$times, 'reason' => 'Stayed late']);
    $correct(['clocked_in_at' => '2026-12-08T06:00:00+03:00', 'clocked_out_at' => '2026-12-08T05:00:00+03:00'])->assertJsonValidationErrorFor('clocked_out_at');
    $correct(['clocked_in_at' => '2026-12-08T06:00:00+03:00', 'clocked_out_at' => '2026-12-08T15:30:00+03:00'])->assertOk()
        ->assertJsonPath('data.minutes', 570)
        ->assertJsonPath('data.to_check', false)
        ->assertJsonPath('data.changes.0.was_out_at', '2026-12-08T14:00:00+03:00')
        ->assertJsonPath('data.changes.0.reason', 'Stayed late');

    $recorded = $this->postJson(($this->to)('clock-ins.store'), [
        'staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'clocked_in_at' => '2026-12-07T06:00:00+03:00', 'clocked_out_at' => '2026-12-07T09:00:00+03:00', 'reason' => 'No power',
    ])->assertCreated()->assertJsonPath('data.recorded_by.id', $manager->id)->assertJsonPath('data.shift', null);
    $this->postJson(($this->to)('clock-ins.remove', ['clock_in' => $recorded->json('data.id')]), ['reason' => 'Another day'])->assertOk()->assertJsonPath('data.removed', true);
    $this->getJson(($this->to)('clock-ins.index'))->assertJsonCount(1, 'data');
    $this->getJson(($this->to)('clock-ins.index', ['status' => 'removed']))->assertJsonCount(1, 'data');

    // A manager's own times are for someone else to put right, and accountants only look.
    $own = ($this->clockIn)('2026-12-08 08:00', '2026-12-08 10:00', $manager);
    $this->postJson(($this->to)('clock-ins.remove', ['clock_in' => $own->id]), ['reason' => 'x'])->assertForbidden();
    $this->postJson(($this->to)('clock-ins.store'), ['staff_id' => $manager->id, 'branch_id' => $this->main->id, 'clocked_in_at' => '2026-12-07T06:00:00+03:00', 'reason' => 'x'])->assertForbidden();
    actingAsStaff($this->gym, StaffRole::Accountant);
    $this->getJson(($this->to)('clock-ins.index'))->assertOk();
    $this->postJson(($this->to)('clock-ins.remove', ['clock_in' => $own->id]), ['reason' => 'x'])->assertForbidden();
    Sanctum::actingAs($this->hana->user);
    $this->getJson(($this->to)('clock-ins.index'))->assertForbidden();
});

it('gives everyone\'s month and its CSV to those who see the rota, and owners set when someone is late', function () {
    ($this->shift)('2026-12-07', '06:00', '14:00');
    ($this->clockIn)('2026-12-07 06:15', '2026-12-07 14:00');
    ($this->clockIn)('2026-12-05 08:00', '2026-12-05 10:00', branch: $this->bole);
    actingAsStaff($this->gym, StaffRole::Accountant);
    $hanas = fn (array $query = []): array => collect($this->getJson(($this->to)('staff-hours.index', $query))->assertOk()->json('data'))->firstWhere('staff.id', $this->hana->id);

    expect($hanas())->toMatchArray(['worked_minutes' => 585, 'extra_minutes' => 120, 'times_late' => 1])
        ->and($hanas(['branch_id' => $this->main->id])['worked_minutes'])->toBe(465)
        ->and($hanas(['month' => '2026-11'])['worked_minutes'])->toBe(0);
    $rows = csvRowsOf($this->get(($this->to)('reports.staff-hours', ['from' => '2026-12-01', 'to' => '2026-12-09']))->assertOk());
    expect(collect($rows)->flatten()->contains('Hana Girma'))->toBeTrue();
    $this->patchJson(($this->to)('settings.update'), ['shifts' => ['late_after_minutes' => 20]])->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Owner);
    $this->patchJson(($this->to)('settings.update'), ['shifts' => ['late_after_minutes' => 121]])->assertJsonValidationErrorFor('shifts.late_after_minutes');
    $this->patchJson(($this->to)('settings.update'), ['shifts' => ['late_after_minutes' => 20]])->assertOk()->assertJsonPath('data.shifts.late_after_minutes', 20);
    expect(ShiftSettings::of($this->gym)->late_after_minutes)->toBe(20)
        ->and($hanas()['times_late'])->toBe(0);

    Sanctum::actingAs($this->hana->user);
    $this->getJson(($this->to)('staff-hours.index'))->assertForbidden();
    $this->getJson(($this->to)('reports.staff-hours'))->assertForbidden();
});
