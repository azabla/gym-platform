<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\PanelUser;
use App\Filament\Staff\Resources\ClassSchedules\ClassScheduleResource;
use App\Filament\Staff\Resources\ClassSchedules\Pages\ListClassSchedules;
use App\Filament\Staff\Resources\GroupClasses\GroupClassResource;
use App\Filament\Staff\Resources\GroupClasses\Pages\ListGroupClasses;
use App\Filament\Staff\Resources\GroupClasses\Pages\ViewGroupClass;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026, 10:00.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->selam->user->update(['name' => 'Selam Tesfaye']);
});

it('lets a manager put a weekly class on the timetable, making its classes', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(ListClassSchedules::class)
        ->callAction('addToTimetable', [
            'class_type_id' => $this->boxing->id,
            'branch_id' => $this->main->id,
            'trainer_staff_id' => $this->selam->id,
            'room' => 'Studio 1',
            'weekday' => 4,
            'starts_at' => '18:00',
            'minutes' => 60,
            'capacity' => 20,
            'starts_on' => '2026-12-01',
        ])
        ->assertHasNoActionErrors()
        ->assertSee(['Boxing', 'Selam Tesfaye']);

    expect(ClassSchedule::query()->sole()->trainer_staff_id)->toBe($this->selam->id)
        ->and(GroupClass::query()->count())->toBe(2);

    Livewire::test(ListClassSchedules::class)
        ->callTableAction('stop', ClassSchedule::query()->sole());

    expect(GroupClass::query()->whereNull('cancelled_at')->count())->toBe(0);
});

it('lists the classes to come, adds a one-off, changes one and cancels another', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $past = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse('2026-11-30 18:00', 'Africa/Addis_Ababa')->utc()]);
    $tomorrow = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa')->utc()]);

    Livewire::test(ListGroupClasses::class)
        ->assertCanSeeTableRecords([$tomorrow])
        ->assertCanNotSeeTableRecords([$past])
        ->filterTable('when', 'past')
        ->assertCanSeeTableRecords([$past])
        ->assertCanNotSeeTableRecords([$tomorrow]);

    Livewire::test(ListGroupClasses::class)
        ->callAction('addOneOff', [
            'class_type_id' => $this->boxing->id, 'branch_id' => $this->bole->id, 'day' => '2026-12-05', 'starts_at' => '09:00', 'minutes' => 90, 'capacity' => 12,
        ])
        ->assertHasNoActionErrors();

    expect(GroupClass::query()->where('branch_id', $this->bole->id)->sole()->starts_at->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-05 09:00');

    Livewire::test(ViewGroupClass::class, ['record' => $tomorrow->getRouteKey()])
        ->callAction('change', ['starts_at' => '19:00', 'capacity' => 25, 'trainer_staff_id' => $this->selam->id])
        ->assertHasNoActionErrors();

    expect($tomorrow->refresh()->capacity)->toBe(25)
        ->and($tomorrow->starts_at->setTimezone('Africa/Addis_Ababa')->format('H:i'))->toBe('19:00');

    Livewire::test(ViewGroupClass::class, ['record' => $tomorrow->getRouteKey()])
        ->callAction('cancelClass', ['reason' => 'Power cut'])
        ->assertHasNoActionErrors();

    expect($tomorrow->refresh()->cancel_reason)->toBe('Power cut');
});

it('shows a trainer only the classes they teach, as My classes, without changing them', function () {
    $mine = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id]);
    $other = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id]);
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    app(CurrentStaff::class)->set($this->selam);
    $this->actingAs(PanelUser::query()->findOrFail($this->selam->user_id), 'staff_panel');

    expect(GroupClassResource::getNavigationLabel())->toBe('My classes');

    Livewire::test(ListGroupClasses::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$other])
        ->assertActionHidden('addOneOff');

    Livewire::test(ViewGroupClass::class, ['record' => $mine->getRouteKey()])
        ->assertActionHidden('change')
        ->assertActionHidden('cancelClass');
});

it('finds the classes without a trainer, and refuses a trainer who is taken then', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $without = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa')->utc()]);
    $taught = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id, 'starts_at' => CarbonImmutable::parse('2026-12-03 18:00', 'Africa/Addis_Ababa')->utc()]);

    Livewire::test(ListGroupClasses::class)
        ->filterTable('trainer', 'none')
        ->assertCanSeeTableRecords([$without])
        ->assertCanNotSeeTableRecords([$taught]);

    Livewire::test(ListGroupClasses::class)
        ->callAction('addOneOff', [
            'class_type_id' => $this->boxing->id, 'branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id, 'day' => '2026-12-03', 'starts_at' => '18:30', 'minutes' => 60, 'capacity' => 12,
        ])
        ->assertNotified('The trainer teaches another class at 3 Dec 2026, 18:00.');

    expect(GroupClass::query()->count())->toBe(2)
        ->and(ClassScheduleResource::trainersAt($this->main->id, '2026-12-03', '18:30', 60))->toBe([$this->selam->id => 'Selam Tesfaye (taken then)'])
        ->and(ClassScheduleResource::trainersAt($this->main->id, '2026-12-03', '18:30', 60, $taught->id))->toBe([$this->selam->id => 'Selam Tesfaye'])
        ->and(ClassScheduleResource::trainersAt($this->main->id))->toBe([$this->selam->id => 'Selam Tesfaye']);
});
