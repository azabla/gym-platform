<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Actions\BookSessionAction;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use App\Filament\Staff\Resources\TrainingPacks\RelationManagers\SessionsRelationManager;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use App\Filament\Staff\Resources\TrainingSessions\Pages\ListTrainingSessions;
use App\Filament\Staff\Resources\TrainingSessions\TrainingSessionResource;
use App\Notifications\TrainingSessionBookedForYou;
use App\Notifications\TrainingSessionDeclinedForYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
});

it('books a session from the training\'s page in the gym\'s time', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    Livewire::test(ViewTrainingPack::class, ['record' => $this->pack->getRouteKey()])
        ->mountAction(BookSessionAction::class)
        ->fillForm(['day' => '2026-12-02', 'time' => '18:30', 'minutes' => 45, 'note' => 'Legs'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $session = TrainingSession::query()->sole();

    expect($session->starts_at->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-02 18:30')
        ->and($session->minutes)->toBe(45)
        ->and($session->note)->toBe('Legs');
});

it('books from the sessions list by choosing the training, offering only the trainer\'s free times', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);
    TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-02 07:00', 'Africa/Addis_Ababa')->utc()]);

    Livewire::test(ListTrainingSessions::class)
        ->mountAction(BookSessionAction::class)
        ->fillForm(['training_pack_id' => $this->pack->id, 'day' => '2026-12-02', 'time' => '07:30', 'minutes' => 60])
        ->callMountedAction()
        ->assertHasActionErrors(['time'])
        ->fillForm(['time' => '08:00'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(TrainingSession::query()->count())->toBe(2);
});

it('lists today\'s sessions and those to mark, and marks one done', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    $earlier = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-01 07:00', 'Africa/Addis_Ababa')->utc()]);
    $later = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-01 18:00', 'Africa/Addis_Ababa')->utc()]);
    $tomorrow = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-02 07:00', 'Africa/Addis_Ababa')->utc()]);

    Livewire::test(ListTrainingSessions::class)
        ->filterTable('when', 'today')
        ->assertCanSeeTableRecords([$earlier, $later])
        ->assertCanNotSeeTableRecords([$tomorrow])
        ->assertTableActionHidden('markDone', $later)
        ->filterTable('when', 'to_mark')
        ->assertCanSeeTableRecords([$earlier])
        ->assertCanNotSeeTableRecords([$later, $tomorrow])
        ->callTableAction('markDone', $earlier);

    expect($earlier->refresh()->status)->toBe(TrainingSessionStatus::Done);
});

it('shows a trainer only their sessions and clients, letting them mark and cancel their own', function () {
    $trainer = actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    $myPack = TrainingPack::factory()->for($this->member)->trainedBy($trainer)->create();
    $mine = TrainingSession::factory()->for($myPack, 'pack')->create();
    $theirs = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::tomorrow()->setTime(9, 0)]);

    expect(TrainingSessionResource::getNavigationLabel())->toBe('My sessions')
        ->and(TrainingPackResource::getNavigationLabel())->toBe('My clients');

    Livewire::test(ListTrainingSessions::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs])
        ->assertTableFilterHidden('trainer')
        ->callTableAction('cancelSession', $mine);

    expect($mine->refresh()->status)->toBe(TrainingSessionStatus::Cancelled);
});

it('lists the training\'s sessions on its page with what is used, booked and left', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $done = TrainingSession::factory()->for($this->pack, 'pack')->status(TrainingSessionStatus::Done)->create(['starts_at' => CarbonImmutable::parse('2026-11-30 07:00')]);
    $booked = TrainingSession::factory()->for($this->pack, 'pack')->create();

    Livewire::test(SessionsRelationManager::class, ['ownerRecord' => $this->pack, 'pageClass' => ViewTrainingPack::class])
        ->assertCanSeeTableRecords([$done, $booked])
        ->assertSee('1 used, 1 booked, 8 left to book, of 10.');
});

it('confirms or declines sessions asked for in the app, telling the member, and tells them of one booked for them', function () {
    Notification::fake();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    $asked = TrainingSession::factory()->for($this->pack, 'pack')->status(TrainingSessionStatus::Requested)->create(['starts_at' => CarbonImmutable::parse('2026-12-02 07:00', 'Africa/Addis_Ababa')->utc(), 'requested_by_member' => true]);
    $other = TrainingSession::factory()->for($this->pack, 'pack')->status(TrainingSessionStatus::Requested)->create(['starts_at' => CarbonImmutable::parse('2026-12-03 07:00', 'Africa/Addis_Ababa')->utc(), 'requested_by_member' => true]);

    expect(TrainingSessionResource::getNavigationBadge())->toBe('2');

    Livewire::test(ListTrainingSessions::class)
        ->filterTable('when', 'asked')
        ->assertCanSeeTableRecords([$asked, $other])
        ->callTableAction('confirmSession', $asked)
        ->callTableAction('declineSession', $other);

    expect($asked->refresh()->status)->toBe(TrainingSessionStatus::Booked)
        ->and($other->refresh()->status)->toBe(TrainingSessionStatus::Declined);

    Notification::assertSentTo($this->member, TrainingSessionBookedForYou::class);
    Notification::assertSentTo($this->member, TrainingSessionDeclinedForYou::class);

    Livewire::test(ViewTrainingPack::class, ['record' => $this->pack->getRouteKey()])
        ->mountAction(BookSessionAction::class)
        ->fillForm(['day' => '2026-12-04', 'time' => '07:00', 'minutes' => 60])
        ->callMountedAction();

    Notification::assertSentToTimes($this->member, TrainingSessionBookedForYou::class, 2);
});
