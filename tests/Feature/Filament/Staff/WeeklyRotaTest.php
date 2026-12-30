<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Filament\Staff\Pages\Inbox;
use App\Filament\Staff\Pages\MyShifts;
use App\Filament\Staff\Pages\WeeklyRota;
use App\Filament\Staff\PanelUser;
use App\Notifications\DaysChangedForYou;
use App\Notifications\SomeoneIsLate;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    // Wednesday noon.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa');
    $this->shift = fn (string $day, string $from, string $until, ?Staff $staff = null): Shift => Shift::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => $this->main->id, 'day' => $day,
        'starts_at' => ($this->at)("{$day} {$from}")->utc(), 'ends_at' => ($this->at)("{$day} {$until}")->utc(),
    ]);
    $this->showScreenSince = fn (Staff $by, string $moment) => ClockInScreen::setUp($this->main, 'Tablet', $by)[0]->forceFill(['created_at' => ($this->at)($moment)->utc()])->save();
});

it('sets someone\'s week, several weekdays at once, and shows the shifts it makes', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(WeeklyRota::class)
        ->assertCanSeeTableRecords([$this->hana])
        ->callTableAction('setWeek', $this->hana, ['hours' => [
            ['weekdays' => [4, 5], 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00'],
            ['weekdays' => [6], 'branch_id' => $this->bole->id, 'starts_at' => '22:00', 'ends_at' => '06:30'],
        ]])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Week saved for Hana Girma.')
        ->assertSee(['06:00–14:00 · Main', '22:00–06:30 · Bole', '24 h 30 min'])
        ->mountTableAction('setWeek', $this->hana)
        ->assertMountedActionModalSee('24 h 30 min a week');

    expect(StaffHour::query()->count())->toBe(3)
        ->and(Shift::query()->where('staff_id', $this->hana->id)->count())->toBe(12);
});

it('says why a week can\'t be set', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(WeeklyRota::class)
        ->callTableAction('setWeek', $this->hana, ['hours' => [
            ['weekdays' => [4, 5], 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00'],
            ['weekdays' => [5], 'branch_id' => $this->bole->id, 'starts_at' => '13:00', 'ends_at' => '18:00'],
        ]])
        ->assertNotified('Two of these hours overlap.');

    expect(StaffHour::query()->count())->toBe(0);
});

it('changes one day from the shifts it has, tells the person, and undoes it', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    StaffHour::setFor($this->hana, [['weekday' => 5, 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00']], app(CurrentStaff::class)->get(), CarbonImmutable::now());

    $page = Livewire::test(WeeklyRota::class)
        ->mountTableAction('changeDay', $this->hana)
        ->setTableActionData(['day' => '2026-12-11']);
    expect(array_values($page->get('mountedActions.0.data.shifts')))->toBe([['branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00']]);

    $page->setTableActionData(['shifts' => [['branch_id' => $this->bole->id, 'starts_at' => '08:00', 'ends_at' => '12:00']], 'note' => 'Covering for Selam'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('08:00–12:00 · Bole')
        ->assertDontSee('06:00–14:00 · Main');

    expect(Shift::query()->onTheRota()->where('day', '2026-12-11')->sole()->note)->toBe('Covering for Selam')
        ->and($this->hana->notifications()->count())->toBe(2);

    $changed = Shift::query()->where('day', '2026-12-11')->orderBy('starts_at')->firstOrFail();
    Livewire::test(WeeklyRota::class)
        ->callTableAction('undo', $this->hana, ['shift_id' => $changed->id])
        ->assertNotified('Change undone.')
        ->assertSee('06:00–14:00 · Main');
});

it('gives days off, and takes them back', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ($this->shift)('2026-12-10', '06:00', '14:00');

    Livewire::test(WeeklyRota::class)
        ->callTableAction('addTimeOff', $this->hana, ['kind' => 'sick', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-11', 'reason' => 'Sick'])
        ->assertHasNoTableActionErrors()
        ->assertSee('Time off')
        ->assertDontSee('06:00–14:00');

    Livewire::test(WeeklyRota::class)
        ->callTableAction('removeTimeOff', $this->hana, ['time_off_id' => StaffTimeOff::query()->sole()->id])
        ->assertNotified('Time off removed.');

    expect(StaffTimeOff::query()->count())->toBe(0);
});

it('shows how the shifts gone by went, and lets a missed one go', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ($this->showScreenSince)($owner, '2026-12-01 08:00');
    $missed = ($this->shift)('2026-12-07', '06:00', '14:00');
    ($this->shift)('2026-12-08', '06:00', '14:00');
    ClockIn::factory()->create(['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'clocked_in_at' => ($this->at)('2026-12-08 07:05')->utc(), 'clocked_out_at' => ($this->at)('2026-12-08 13:15')->utc()]);
    ($this->shift)('2026-12-09', '11:00', '15:00');

    Livewire::test(WeeklyRota::class)
        ->assertSee(['06:00–14:00 · Main · missed', '1 h 5 min late, left 45 min early', '11:00–15:00 · Main · not in yet'])
        ->callTableAction('takeOff', $this->hana, ['shift_id' => $missed->id, 'note' => 'The branch had no power'])
        ->assertNotified('Shift taken off the rota.')
        ->assertDontSee('missed');

    expect($missed->refresh()->note)->toBe('The branch had no power');
});

it('shows one branch\'s staff and shifts when it is chosen', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $atBole = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $atBole->assignToBranches($this->bole);
    ($this->shift)('2026-12-10', '06:00', '14:00');
    ($this->shift)('2026-12-10', '16:00', '20:00')->forceFill(['branch_id' => $this->bole->id])->save();

    Livewire::test(WeeklyRota::class)
        ->filterTable('branch', $this->main->id)
        ->assertCanSeeTableRecords([$this->hana])
        ->assertCanNotSeeTableRecords([$atBole])
        ->assertSee('06:00–14:00')
        ->assertDontSee('16:00–20:00');
});

it('moves between weeks, as far as shifts are made', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(WeeklyRota::class)
        ->assertSee('7 Dec 2026 to 13 Dec 2026')
        ->callAction('previousWeek')
        ->assertSee('30 Nov 2026 to 6 Dec 2026')
        ->callAction('thisWeek')
        ->callAction('nextWeek')
        ->assertSee('14 Dec 2026 to 20 Dec 2026');

    Livewire::withQueryParams(['week' => '2027-01-05'])->test(WeeklyRota::class)
        ->assertSee('4 Jan 2027 to 10 Jan 2027')
        ->assertActionDisabled('nextWeek');
});

it('lets a manager change only the staff they manage at their branches, and nothing gone by of their own', function () {
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $atMain = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant]);
    $atMain->assignToBranches($this->main);
    $atBole = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $atBole->assignToBranches($this->bole);
    $trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $trainer->assignToBranches($this->main);
    ($this->shift)('2026-12-08', '06:00', '14:00', $manager);
    ($this->shift)('2026-12-08', '06:00', '14:00', $atMain);

    Livewire::test(WeeklyRota::class)
        ->assertCanSeeTableRecords([$manager, $owner, $atMain, $trainer, $this->hana])
        ->assertCanNotSeeTableRecords([$atBole])
        ->assertTableActionVisible('setWeek', $atMain)
        ->assertTableActionVisible('takeOff', $atMain)
        ->assertTableActionVisible('setWeek', $manager)
        ->assertTableActionHidden('takeOff', $manager)
        ->assertTableActionHidden('setWeek', $owner)
        // Hana also works at Bole, which this manager doesn't.
        ->assertTableActionHidden('setWeek', $this->hana)
        ->assertTableActionHidden('setWeek', $trainer)
        ->assertTableActionVisible('trainerHours', $trainer)
        ->callTableAction('addTimeOff', $manager, ['kind' => 'sick', 'starts_on' => '2026-12-08', 'ends_on' => '2026-12-08'])
        ->assertHasTableActionErrors(['starts_on']);
});

it('lets an accountant look and change nothing, and keeps everyone else to their own shifts', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Accountant);

    Livewire::test(WeeklyRota::class)
        ->assertCanSeeTableRecords([$this->hana])
        ->assertTableActionHidden('setWeek', $this->hana)
        ->assertTableActionHidden('changeDay', $this->hana)
        ->assertTableActionHidden('addTimeOff', $this->hana);

    foreach ([StaffRole::Receptionist, StaffRole::Trainer] as $role) {
        actingAsStaffInPanel($this->gym, $role);
        expect(WeeklyRota::canAccess())->toBeFalse()->and(MyShifts::canAccess())->toBeTrue();
    }
});

it('shows someone their own shifts to come, and how the last ones went', function () {
    $selam = actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    ($this->showScreenSince)($selam, '2026-12-01 08:00');
    $past = ($this->shift)('2026-12-08', '06:00', '14:00', $selam);
    $toCome = ($this->shift)('2026-12-10', '06:00', '14:00', $selam);
    $hanas = ($this->shift)('2026-12-10', '14:00', '20:00');

    Livewire::test(MyShifts::class)
        ->assertCanSeeTableRecords([$toCome])
        ->assertCanNotSeeTableRecords([$past, $hanas])
        ->filterTable('when', 'past')
        ->assertCanSeeTableRecords([$past])
        ->assertCanNotSeeTableRecords([$toCome])
        ->assertSee('missed');
});

it('opens the shifts a message is about from the inbox', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $owner->notifyNow(SomeoneIsLate::for(($this->shift)('2026-12-08', '06:00', '14:00')), ['database']);
    Livewire::test(Inbox::class)
        ->callTableAction('open', $owner->notifications()->sole())
        ->assertRedirect(WeeklyRota::getUrl(['week' => '2026-12-08']));

    app(CurrentStaff::class)->set($this->hana);
    $this->actingAs(PanelUser::query()->findOrFail($this->hana->user_id), 'staff_panel');
    $this->hana->notifyNow(DaysChangedForYou::for($this->hana, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-10'), $owner), ['database']);
    Livewire::test(Inbox::class)
        ->callTableAction('open', $this->hana->notifications()->sole())
        ->assertRedirect(MyShifts::getUrl());
});
