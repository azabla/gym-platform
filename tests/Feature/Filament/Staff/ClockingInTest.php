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
use App\Domains\Shifts\Models\ShiftSettings;
use App\Filament\Staff\Livewire\ClockButton;
use App\Filament\Staff\Pages\ClockIns;
use App\Filament\Staff\Pages\ClockInScreens;
use App\Filament\Staff\Pages\DoorScreen;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Pages\Hours;
use App\Filament\Staff\Pages\MyShifts;
use App\Filament\Staff\PanelUser;
use App\Filament\Staff\Support\ClockInCookie;
use App\Filament\Staff\Widgets\OnNow;
use App\Reports\HoursReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cookie;
use Livewire\Livewire;

beforeEach(function () {
    // Wednesday, ten minutes into Hana's shift.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 06:10', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    $this->hana->assignToBranches($this->main);
    $this->at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Africa/Addis_Ababa');
    $this->shift = fn (string $day, string $from, string $until, ?Staff $staff = null): Shift => Shift::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => $this->main->id, 'day' => $day,
        'starts_at' => ($this->at)("{$day} {$from}")->utc(), 'ends_at' => ($this->at)("{$day} {$until}")->utc(),
    ]);
    $this->clockIn = fn (string $from, ?string $until, ?Staff $staff = null, ?Branch $branch = null): ClockIn => ClockIn::factory()->create([
        'staff_id' => ($staff ?? $this->hana)->id, 'branch_id' => ($branch ?? $this->main)->id,
        'clocked_in_at' => ($this->at)($from)->utc(), 'clocked_out_at' => $until === null ? null : ($this->at)($until)->utc(),
    ]);
    $this->setUpScreen = function (?Branch $branch = null): ClockInScreen {
        [$this->screen, $this->token] = ClockInScreen::setUp($branch ?? $this->main, 'Front desk tablet', $this->owner);
        $this->screen->forceFill(['created_at' => ($this->at)('2026-12-01 00:00')->utc()])->save();

        return $this->screen;
    };
    $this->actAs = function (Staff $staff): void {
        actingAsStaffInPanel($this->gym, $staff->role);
        app(CurrentStaff::class)->set($staff);
        $this->actingAs(PanelUser::query()->findOrFail($staff->user_id), 'staff_panel');
    };
});

it('clocks someone in and out from any page with the code on the screen, and says when the code is wrong', function () {
    ($this->setUpScreen)();
    ($this->shift)('2026-12-09', '06:00', '14:00');
    ($this->actAs)($this->hana);
    $wrong = collect(['0000', '1111', '2222'])->first(fn (string $code): bool => ! ClockInScreen::anyShows($this->main, $code, CarbonImmutable::now()));

    $this->get(MyShifts::getUrl(tenant: $this->gym))->assertOk()->assertSeeLivewire(ClockButton::class);

    $button = Livewire::test(ClockButton::class)
        ->mountAction('clockIn')
        ->assertMountedActionModalSee('Your shift: 06:00–14:00 at Main.')
        ->assertActionDataSet(['branch_id' => $this->main->id])
        ->setActionData(['code' => $wrong])
        ->callMountedAction()
        ->assertNotified("That isn't the code on the screen at Main now. It changes every minute.");
    expect(ClockIn::query()->count())->toBe(0);

    $button->setActionData(['code' => $this->screen->code(CarbonImmutable::now())])
        ->callMountedAction()
        ->assertNotified('Clocked in at 06:10.')
        ->assertSee('Clock out (in since 06:10)');

    $this->travelTo(($this->at)('2026-12-09 14:02'));
    Livewire::test(ClockButton::class)
        ->callAction('clockOut', ['code' => $this->screen->code(CarbonImmutable::now())])
        ->assertNotified('Clocked out at 14:02, after 7 h 52 min.');

    expect(ClockIn::openOf($this->hana))->toBeNull();
});

it('offers to clock in only where a screen shows the code, and reminds someone who forgot to clock out', function () {
    ($this->setUpScreen)($this->bole);
    ($this->actAs)($this->hana);
    Livewire::test(ClockButton::class)->assertDontSee('Clock in');

    ($this->setUpScreen)();
    ($this->clockIn)('2026-12-08 06:00', null)->closeForThem(($this->at)('2026-12-08 14:00')->utc(), CarbonImmutable::now());

    Livewire::test(ClockButton::class)
        ->assertSee('Clock in')
        ->mountAction('clockIn')
        ->assertMountedActionModalSee(['You have no shift now.', "You didn't clock out on Tue 8 Dec"]);
});

it('shows the code only in a browser an owner or manager set up, until they stop it', function () {
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(DoorScreen::class)
        ->assertDontSee('Staff clock-in code')
        ->assertActionHidden('stopCode')
        ->callAction('showCode', ['branch_id' => $this->main->id, 'name' => 'Front desk tablet'])
        ->assertHasNoActionErrors()
        ->assertRedirect();

    $screen = ClockInScreen::query()->sole();
    $cookie = Cookie::queued(ClockInCookie::name($this->gym));
    expect($screen->branch_id)->toBe($this->main->id)
        ->and($screen->set_up_by_staff_id)->toBe($manager->id)
        ->and($cookie?->isHttpOnly())->toBeTrue()
        ->and(ClockInScreen::holding((string) $cookie?->getValue())?->id)->toBe($screen->id);

    // The browser holding the cookie shows it whoever is signed in; another doesn't.
    $code = $screen->code(CarbonImmutable::now());
    ($this->actAs)($this->hana);
    $this->withCookie(ClockInCookie::name($this->gym), (string) $cookie?->getValue())
        ->get(DoorScreen::getUrl(tenant: $this->gym))->assertOk()
        ->assertSee(['Staff clock-in code, Main', $code])
        ->assertCookie(ClockInCookie::name($this->gym));
    expect($screen->refresh()->last_seen_at)->not->toBeNull();
    $this->withCookie(ClockInCookie::name($this->gym), 'another')->get(DoorScreen::getUrl(tenant: $this->gym))->assertOk()->assertDontSee('Staff clock-in code');
    Livewire::withCookies([ClockInCookie::name($this->gym) => (string) $cookie?->getValue()])->test(DoorScreen::class)
        ->assertActionHidden('showCode')
        ->assertActionHidden('stopCode');

    ($this->actAs)($manager);
    Livewire::withCookies([ClockInCookie::name($this->gym) => (string) $cookie?->getValue()])->test(DoorScreen::class)
        ->callAction('stopCode');
    expect($screen->refresh()->removed_at)->not->toBeNull();
});

it('lists the screens at their branches for owners and managers, who remove a lost one', function () {
    $lost = ($this->setUpScreen)();
    $elsewhere = ($this->setUpScreen)($this->bole);
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ClockInScreens::class)
        ->assertCanSeeTableRecords([$lost])
        ->assertCanNotSeeTableRecords([$elsewhere])
        ->callTableAction('remove', $lost)
        ->assertNotified('Screen removed.')
        ->assertCanNotSeeTableRecords([$lost]);
    expect($lost->refresh()->removed_at)->not->toBeNull();

    foreach ([StaffRole::Accountant, StaffRole::Receptionist] as $role) {
        actingAsStaffInPanel($this->gym, $role);
        expect(ClockInScreens::canAccess())->toBeFalse();
    }
});

it('shows who came and went with the shift it was for, and corrects a forgotten clock-out keeping what it was', function () {
    ($this->setUpScreen)();
    ($this->shift)('2026-12-08', '06:00', '14:00');
    $forgotten = ($this->clockIn)('2026-12-08 05:55', null);
    $forgotten->closeForThem(($this->at)('2026-12-08 14:00')->utc(), CarbonImmutable::now());
    $extra = ($this->clockIn)('2026-12-07 16:00', '2026-12-07 18:30');
    $atBole = ($this->clockIn)('2026-12-07 10:00', '2026-12-07 11:00', $this->owner, $this->bole);
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    expect(ClockIns::getNavigationBadge())->toBe('1');

    Livewire::test(ClockIns::class)
        ->assertCanSeeTableRecords([$forgotten, $extra], inOrder: true)
        ->assertCanNotSeeTableRecords([$atBole])
        ->assertTableColumnStateSet('shift', '06:00–14:00', $forgotten)
        ->assertTableColumnStateSet('shift', null, $extra)
        ->assertTableColumnStateSet('marks', ['To check'], $forgotten)
        ->mountTableAction('correct', $forgotten)
        ->setTableActionData(['from' => '05:55', 'until' => '15:10', 'reason' => 'Stayed for the delivery'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified('Time corrected.')
        ->assertTableColumnStateSet('marks', ['Corrected'], $forgotten)
        ->mountTableAction('changes', $forgotten)
        ->assertMountedActionModalSee(['Changed 05:55 to 14:00 into 05:55 to 15:10.', 'Stayed for the delivery', (string) $manager->user->name]);

    expect($forgotten->refresh()->minutes())->toBe(555)
        ->and(ClockIns::getNavigationBadge())->toBeNull();
});

it('records a time for someone who couldn\'t clock in, across midnight too, and removes one made by mistake', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $page = Livewire::test(ClockIns::class)
        ->callAction('record', ['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'day' => '2026-12-07', 'from' => '22:00', 'until' => '06:00', 'reason' => 'The screen was off'])
        ->assertHasNoActionErrors()
        ->assertNotified('Time recorded for Hana Girma.');
    $clockIn = ClockIn::query()->sole();
    expect($clockIn->minutes())->toBe(480);

    $page->assertTableColumnStateSet('marks', ['By hand'], $clockIn)
        ->callAction('record', ['staff_id' => $this->hana->id, 'branch_id' => $this->main->id, 'day' => '2026-12-08', 'from' => '05:00', 'until' => '09:00', 'reason' => 'Again'])
        ->assertNotified('This person is already clocked in for part of that time.')
        ->unmountAction()
        ->callTableAction('remove', $clockIn, ['reason' => 'It was another day'])
        ->assertNotified('Clock-in removed.')
        ->assertCanNotSeeTableRecords([$clockIn])
        ->filterTable('status', 'removed')
        ->assertCanSeeTableRecords([$clockIn])
        ->assertTableActionHidden('correct', $clockIn);
});

it('lets nobody correct their own time but an owner, and accountants only look', function () {
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $own = ($this->clockIn)('2026-12-08 06:00', '2026-12-08 14:00', $manager);
    $hanas = ($this->clockIn)('2026-12-08 06:00', '2026-12-08 14:00');

    Livewire::test(ClockIns::class)
        ->assertTableActionHidden('correct', $own)
        ->assertTableActionHidden('remove', $own)
        ->assertTableActionVisible('correct', $hanas);

    actingAsStaffInPanel($this->gym, StaffRole::Accountant);
    Livewire::test(ClockIns::class)
        ->assertCanSeeTableRecords([$own, $hanas])
        ->assertTableActionHidden('correct', $hanas)
        ->assertActionHidden('record');

    ($this->actAs)($this->hana);
    expect(ClockIns::canAccess())->toBeFalse()
        ->and(Hours::canAccess())->toBeFalse();
});

it('adds up each person\'s month, for the branch chosen, and downloads it', function () {
    ($this->setUpScreen)();
    ($this->shift)('2026-12-07', '06:00', '14:00');
    ($this->clockIn)('2026-12-07 06:30', '2026-12-07 14:00');
    ($this->shift)('2026-12-08', '06:00', '14:00');
    ($this->clockIn)('2026-12-05 08:00', '2026-12-05 10:00', branch: $this->bole);
    ($this->clockIn)('2026-11-10 06:00', '2026-11-10 09:00');
    $gone = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $gone->user->update(['name' => 'Dawit Alemu']);
    ($this->clockIn)('2026-12-02 06:00', '2026-12-02 07:00', $gone);
    $gone->delete();
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    $page = Livewire::test(Hours::class)
        ->assertCanSeeTableRecords([$this->hana, $gone])
        ->assertTableColumnStateSet('worked', '9 h 30 min', $this->hana)
        ->assertTableColumnStateSet('planned', '16 h', $this->hana)
        ->assertTableColumnStateSet('extra', '2 h', $this->hana)
        ->assertTableColumnStateSet('late', 1, $this->hana)
        ->assertTableColumnStateSet('missed', 1, $this->hana)
        ->filterTable('branch', $this->main->id)
        ->assertTableColumnStateSet('worked', '7 h 30 min', $this->hana)
        ->filterTable('month', '2026-11')
        ->assertCanNotSeeTableRecords([$gone])
        ->assertTableColumnStateSet('worked', '3 h', $this->hana);
    $page->callAction('download')->assertFileDownloaded();

    $rows = collect((new HoursReport(new ReportPeriod($this->gym, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'))))->rows());
    expect($rows->firstWhere(0, 'Hana Girma'))->toBe(['Hana Girma', 'receptionist', '2', '16.00', '9.50', '2.00', '1', '30', '0', '0', '1', '0'])
        ->and($rows->firstWhere(0, 'Dawit Alemu')[4])->toBe('1.00');
});

it('shows who is in now to everyone at the branch, and who hasn\'t come only to those who see the rota', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    expect(OnNow::canView())->toBeFalse();

    ($this->setUpScreen)();
    $selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $selam->user->update(['name' => 'Selam Bekele']);
    ($this->shift)('2026-12-09', '05:00', '13:00', $selam);
    $in = ($this->clockIn)('2026-12-09 05:58', null);
    $atBole = ($this->clockIn)('2026-12-09 06:00', null, $this->owner, $this->bole);

    expect(OnNow::canView())->toBeTrue();
    Livewire::test(OnNow::class)
        ->assertCanSeeTableRecords([$in, $atBole])
        ->assertSee(['05:58', 'Not in yet: Selam Bekele (05:00–13:00, Main)']);

    ($this->actAs)($this->hana);
    Livewire::test(OnNow::class)
        ->assertCanSeeTableRecords([$in])
        ->assertCanNotSeeTableRecords([$atBole])
        ->assertDontSee('Not in yet');
});

it('lets owners set after how many minutes someone is late, and shows staff their own month', function () {
    ($this->setUpScreen)();
    ($this->shift)('2026-12-07', '06:00', '14:00');
    ($this->clockIn)('2026-12-07 06:15', '2026-12-07 14:00');
    ($this->actAs)($this->hana);
    Livewire::test(MyShifts::class)->assertSee('Worked in Dec 2026: 7 h 45 min. Late once.');
    Livewire::test(GymSettings::class)->assertSee('10 minutes')->assertActionDoesNotExist(TestAction::make('changeLateMinutes')->schemaComponent('shifts'));

    ($this->actAs)($this->owner);
    Livewire::test(GymSettings::class)
        ->callAction(TestAction::make('changeLateMinutes')->schemaComponent('shifts'), ['late_after_minutes' => 121])
        ->assertHasActionErrors(['late_after_minutes'])
        ->unmountAction()
        ->callAction(TestAction::make('changeLateMinutes')->schemaComponent('shifts'), ['late_after_minutes' => 20])
        ->assertHasNoActionErrors();
    expect(ShiftSettings::of($this->gym)->late_after_minutes)->toBe(20);

    ($this->actAs)($this->hana);
    Livewire::test(MyShifts::class)->assertSee('Worked in Dec 2026: 7 h 45 min.')->assertDontSee('Late once.');
});
