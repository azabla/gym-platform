<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Rules\LeaveYear;
use App\Domains\Shifts\Leave\LeaveBalances;
use App\Domains\Shifts\Models\LeaveAllowance;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Filament\Staff\Pages\LeavePage;
use App\Filament\Staff\Pages\MyShifts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
 * How many days of leave people have left (ADR 0085).
 */

beforeEach(function () {
    Notification::fake();
    // Monday noon.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->assignToBranches($this->main);
    StaffHour::setFor($this->hana, array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00'], [1, 2, 3, 4, 5]), $this->owner, CarbonImmutable::now());
    $this->give = fn (string $from, string $until, LeaveKind $kind = LeaveKind::Annual) => StaffTimeOff::add($this->hana, CarbonImmutable::parse($from), CarbonImmutable::parse($until), 'Private', $this->owner, CarbonImmutable::now(), $kind);
    // Hana's annual days allowed, taken and left in the leave year of a day.
    $this->daysOn = function (string $day): array {
        $balance = LeaveBalances::ofOne($this->gym, $this->hana, CarbonImmutable::parse($day));

        return [$balance->allowed(), $balance->taken(LeaveKind::Annual), $balance->left()];
    };
    $this->to = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => $this->gym->slug, ...$parameters]);
});

it('knows the leave year a day is in, for each start', function (LeaveYear $year, string $day, string $startsOn, string $endsOn) {
    expect(array_map(fn (CarbonImmutable $date): string => $date->toDateString(), $year->around(CarbonImmutable::parse($day))))->toBe([$startsOn, $endsOn]);
})->with([
    [LeaveYear::January, '2026-12-31', '2026-01-01', '2026-12-31'],
    [LeaveYear::Meskerem, '2026-09-10', '2025-09-11', '2026-09-10'],
    [LeaveYear::Meskerem, '2026-09-11', '2026-09-11', '2027-09-11'],
    // After an Ethiopian leap year the new year is a day later.
    [LeaveYear::Meskerem, '2027-09-12', '2027-09-12', '2028-09-10'],
    [LeaveYear::Hamle, '2026-07-07', '2025-07-08', '2026-07-07'],
    [LeaveYear::Hamle, '2027-01-01', '2026-07-08', '2027-07-07'],
]);

it('counts leave over two leave years in each, and moves with when the gym\'s year starts', function () {
    ($this->give)('2026-12-30', '2027-01-04');
    ($this->give)('2026-12-08', '2026-12-08', LeaveKind::Sick);

    expect(($this->daysOn)('2026-12-07'))->toBe([16, 2, 14])
        ->and(($this->daysOn)('2027-01-01'))->toBe([16, 2, 14]);

    GymRules::of($this->gym)->set(['annual_leave_days' => 3, 'leave_year_starts' => 'meskerem'], $this->owner);

    expect(($this->daysOn)('2026-12-07'))->toBe([3, 4, -1]);
});

it('gives one person their own days, and extra ones in one year', function () {
    $set = fn (?int $days, int $extra) => LeaveAllowance::setFor($this->hana, $days, $extra, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'), $this->owner);
    $set(20, 3);

    expect(($this->daysOn)('2026-12-07')[0])->toBe(23)->and(($this->daysOn)('2027-06-01')[0])->toBe(20);

    $set(null, 0);

    expect(($this->daysOn)('2026-12-07')[0])->toBe(16)->and(LeaveAllowance::query()->count())->toBe(0);
});

it('shows and sets days on the Leave page', function () {
    ($this->give)('2026-12-08', '2026-12-09');
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(LeavePage::class)
        ->assertTableColumnStateSet('left', 14, $this->hana)
        ->callTableAction('setDays', $this->hana, ['days_a_year' => 61, 'extra_days' => 0])
        ->assertHasTableActionErrors(['days_a_year']);

    Livewire::test(LeavePage::class)
        ->callTableAction('setDays', $this->hana, ['days_a_year' => 18, 'extra_days' => 2])
        ->assertHasNoTableActionErrors()
        ->assertTableColumnStateSet('left', 18, $this->hana)
        ->filterTable('year', '2027-01-01')
        ->assertTableColumnStateSet('left', 18, $this->hana)
        ->assertTableColumnStateSet('taken', 0, $this->hana);
});

it('keeps people\'s leave to them, owners and those who manage them', function () {
    $bole = Branch::factory()->for($this->gym)->create();
    $selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $selam->assignToBranches($bole);
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(LeavePage::class)
        ->assertCanSeeTableRecords([$this->hana, $manager])
        ->assertCanNotSeeTableRecords([$selam, $this->owner])
        ->assertTableActionVisible('setDays', $this->hana)
        ->assertTableActionHidden('setDays', $manager);

    Sanctum::actingAs($manager->user);
    $seen = $this->getJson(($this->to)('leave.index'))->assertOk()->assertJsonPath('starts_on', '2026-01-01');
    expect(collect($seen->json('data'))->pluck('staff.id')->sort()->values()->all())->toBe([$this->hana->id, $manager->id]);
    $this->putJson(($this->to)('staff.leave.update', ['staff' => $manager->id]), ['days_a_year' => 40, 'extra_days' => 0])->assertForbidden();
    $this->putJson(($this->to)('staff.leave.update', ['staff' => $selam->id]), ['days_a_year' => 40, 'extra_days' => 0])->assertForbidden();
    $this->putJson(($this->to)('staff.leave.update', ['staff' => $this->hana->id]), ['days_a_year' => 20, 'extra_days' => 1])->assertOk()->assertJsonPath('data.left', 21);

    foreach ([StaffRole::Accountant, StaffRole::Receptionist, StaffRole::Trainer] as $role) {
        Sanctum::actingAs(actingAsStaffInPanel($this->gym, $role)->user);
        expect(LeavePage::canAccess())->toBeFalse();
        $this->getJson(($this->to)('leave.index'))->assertForbidden();
        $this->getJson(($this->to)('leave.mine'))->assertOk()->assertJsonPath('data.left', 16);
        Livewire::test(MyShifts::class)->assertSee('Annual leave left this leave year: 16 of 16 days.');
    }
});
