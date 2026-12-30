<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Actions\BookSessionAction;
use App\Filament\Staff\Pages\TrainerHours;
use App\Filament\Staff\PanelUser;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->abebe = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->abebe->user->update(['name' => 'Abebe Kebede']);
});

it('lets a manager set a trainer\'s week by weekday and branch', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(TrainerHours::class)
        ->assertCanSeeTableRecords([$this->abebe])
        ->assertSee('Whenever the branch is open')
        ->callTableAction('setHours', $this->abebe, ['hours' => [
            ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '10:00'],
            ['weekday' => 2, 'branch_id' => $this->bole->id, 'starts_at' => '15:00', 'ends_at' => '18:00'],
        ]])
        ->assertHasNoTableActionErrors()
        ->assertSee(['07:00–10:00 · Main', '15:00–18:00 · Bole']);

    expect(TrainerHour::query()->count())->toBe(2);
});

it('refuses overlapping windows', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(TrainerHours::class)
        ->callTableAction('setHours', $this->abebe, ['hours' => [
            ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '10:00'],
            ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '09:00', 'ends_at' => '11:00'],
        ]])
        ->assertNotified('Two windows on the same day overlap.');

    expect(TrainerHour::query()->count())->toBe(0);
});

it('has a trainer ask for time off at a gym with shifts', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    $trainer = app(CurrentStaff::class)->get();

    Livewire::test(TrainerHours::class)
        ->assertActionVisible('askForTimeOff')
        ->assertTableActionHidden('addTimeOff', $trainer);
});

it('lets a trainer add their own time off at a gym without shifts, cancelling the sessions on it, but not set hours', function () {
    actingAsOrganization($this->gym);
    HiddenFeature::setTo($this->gym, [Feature::Shifts], Staff::factory()->for($this->gym)->owner()->create());
    $pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->trainedBy($this->abebe)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
    $session = TrainingSession::factory()->for($pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-03 07:00', 'Africa/Addis_Ababa')->utc()]);
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    app(CurrentStaff::class)->set($this->abebe);
    $this->actingAs(PanelUser::query()->findOrFail($this->abebe->user_id), 'staff_panel');

    expect(TrainerHours::getNavigationLabel())->toBe('My hours');

    Livewire::test(TrainerHours::class)
        ->assertCanSeeTableRecords([$this->abebe])
        ->assertTableActionHidden('setHours', $this->abebe)
        ->mountTableAction('addTimeOff', $this->abebe)
        ->setTableActionData(['kind' => 'sick', 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-04', 'reason' => 'Sick'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('Sick');

    expect(TrainerTimeOff::query()->sole()->reason)->toBe('Sick')
        ->and($session->refresh()->status)->toBe(TrainingSessionStatus::Cancelled);

    Livewire::test(TrainerHours::class)
        ->callTableAction('removeTimeOff', $this->abebe, ['time_off_id' => TrainerTimeOff::query()->sole()->id]);

    expect(TrainerTimeOff::query()->count())->toBe(0);
});

it('shows a receptionist every trainer\'s week without letting them change it', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    Livewire::test(TrainerHours::class)
        ->assertCanSeeTableRecords([$this->abebe])
        ->assertTableActionHidden('setHours', $this->abebe)
        ->assertTableActionHidden('addTimeOff', $this->abebe);
});

it('offers the trainer\'s free times when booking', function () {
    actingAsOrganization($this->gym);
    TrainerHour::setFor($this->abebe, [['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '09:00']]);
    $pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->trainedBy($this->abebe)->create(['branch_id' => $this->main->id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    Livewire::test(ViewTrainingPack::class, ['record' => $pack->getRouteKey()])
        ->mountAction(BookSessionAction::class)
        ->fillForm(['day' => '2026-12-02', 'minutes' => 60, 'time' => '09:00'])
        ->callMountedAction()
        ->assertHasActionErrors(['time'])
        ->fillForm(['time' => '08:00'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(TrainingSession::query()->sole()->starts_at->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-02 08:00');
});
