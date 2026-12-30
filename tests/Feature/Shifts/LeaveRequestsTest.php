<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Shifts\Enums\RequestStatus;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Pages\MyShifts;
use App\Filament\Staff\Pages\ShiftRequests;
use App\Notifications\DaysChangedForYou;
use App\Notifications\TimeOffAnswered;
use App\Notifications\TimeOffAsked;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
 * Asking for time off, and answering (ADR 0085).
 */

beforeEach(function () {
    Notification::fake();
    // Monday noon.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->works = function (StaffRole $role, Branch ...$branches): Staff {
        $staff = Staff::factory()->for($this->gym)->create(['role' => $role]);
        $staff->assignToBranches(...$branches);

        return $staff;
    };
    $this->manager = ($this->works)(StaffRole::Manager, $this->main);
    $this->elsewhere = ($this->works)(StaffRole::Manager, $this->bole);
    $this->hana = ($this->works)(StaffRole::Receptionist, $this->main);
    StaffHour::setFor($this->hana, array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $this->main->id, 'starts_at' => '06:00', 'ends_at' => '14:00'], [1, 2, 3, 4, 5]), $this->owner, CarbonImmutable::now());
    $this->ask = fn (Staff $staff, string $from, string $until, LeaveKind $kind = LeaveKind::Annual): LeaveRequest => LeaveRequest::ask($staff, $kind, CarbonImmutable::parse($from), CarbonImmutable::parse($until), 'My wedding');
    $this->to = fn (string $name, ?LeaveRequest $request = null): string => route("api.v1.organizations.leave-requests.{$name}", ['organization' => $this->gym->slug, ...($request === null ? [] : ['leave_request' => $request->id])]);
});

it('changes nothing until it is approved, and tells who can answer', function () {
    // Without the news of the week set above.
    Notification::fake();
    $request = ($this->ask)($this->hana, '2026-12-10', '2026-12-13');

    expect(StaffTimeOff::query()->count())->toBe(0);
    Notification::assertSentTo([$this->owner, $this->manager], TimeOffAsked::class);
    Notification::assertNotSentTo([$this->elsewhere, $this->hana], TimeOffAsked::class);

    $request->approve($this->manager, CarbonImmutable::now());

    expect(StaffTimeOff::query()->sole()->reason)->toBe('My wedding')
        // Thursday and Friday, not the weekend.
        ->and(LeaveDay::query()->where('kind', LeaveKind::Annual)->count())->toBe(2)
        ->and($request->refresh()->answered_by_staff_id)->toBe($this->manager->id);
    // Told once, of the answer.
    Notification::assertSentToTimes($this->hana, TimeOffAnswered::class, 1);
    Notification::assertNotSentTo($this->hana, DaysChangedForYou::class);
});

it('is answered once', function (Closure $first) {
    $request = ($this->ask)($this->hana, '2026-12-10', '2026-12-10');
    $stale = LeaveRequest::query()->findOrFail($request->id);
    $first($request, $this->manager);

    expect(fn () => $stale->approve($this->owner, CarbonImmutable::now()))->toThrow(ShiftRefused::class)
        ->and(StaffTimeOff::query()->count())->toBe($request->status === RequestStatus::Approved ? 1 : 0);
})->with([
    'approved' => [fn (LeaveRequest $request, Staff $by) => $request->approve($by, CarbonImmutable::now())],
    'refused' => [fn (LeaveRequest $request, Staff $by) => $request->refuse('Busy week', $by, CarbonImmutable::now())],
    'taken back' => [fn (LeaveRequest $request) => $request->withdraw()],
]);

it('refuses days that can\'t be asked for', function (StaffRole $role, string $from, string $until, string $message) {
    $person = $role === StaffRole::Receptionist ? $this->hana : ($this->works)($role, $this->main);
    ($this->ask)($person, '2026-12-20', '2026-12-22');

    expect(fn () => ($this->ask)($person, $from, $until))->toThrow(ShiftRefused::class, $message);
})->with([
    'overlapping one that waits' => [StaffRole::Receptionist, '2026-12-22', '2026-12-24', 'already'],
    'too long ago' => [StaffRole::Receptionist, '2026-11-05', '2026-11-05', '31'],
    'a trainer\'s day gone by' => [StaffRole::Trainer, '2026-12-06', '2026-12-08', 'today at the earliest'],
]);

it('cancels a trainer\'s sessions only once it is approved', function () {
    $trainer = ($this->works)(StaffRole::Trainer, $this->main);
    $pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->trainedBy($trainer)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
    $session = TrainingSession::factory()->for($pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-10 07:00', 'Africa/Addis_Ababa')->utc()]);
    $request = ($this->ask)($trainer, '2026-12-10', '2026-12-10', LeaveKind::Sick);
    Sanctum::actingAs($this->manager->user);

    expect($session->refresh()->status)->toBe(TrainingSessionStatus::Booked);
    $this->getJson(($this->to)('show', $request))->assertOk()->assertJsonPath('data.sessions', 1)->assertJsonPath('data.classes', 0);

    $this->postJson(($this->to)('approve', $request))->assertOk()->assertJsonPath('data.status', 'approved');

    expect($session->refresh()->status)->toBe(TrainingSessionStatus::Cancelled)
        ->and(TrainerTimeOff::query()->sole()->kind)->toBe(LeaveKind::Sick);
});

it('keeps a trainer\'s request waiting when its first day has gone', function () {
    $trainer = ($this->works)(StaffRole::Trainer, $this->main);
    $request = ($this->ask)($trainer, '2026-12-08', '2026-12-10');
    $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00', 'Africa/Addis_Ababa'));
    Sanctum::actingAs($this->manager->user);

    $this->postJson(($this->to)('approve', $request))->assertUnprocessable();

    expect($request->refresh()->status)->toBe(RequestStatus::Waiting)->and(TrainerTimeOff::query()->count())->toBe(0);
});

it('is seen and answered only by who manages the person', function () {
    $request = ($this->ask)($this->hana, '2026-12-10', '2026-12-10');
    $ownRequest = ($this->ask)($this->manager, '2026-12-10', '2026-12-10');
    $colleague = ($this->works)(StaffRole::Receptionist, $this->main);
    $accountant = ($this->works)(StaffRole::Accountant, $this->main);

    foreach ([$colleague, $accountant, $this->elsewhere] as $other) {
        Sanctum::actingAs($other->user);
        $this->getJson(($this->to)('index'))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(($this->to)('show', $request))->assertNotFound();
        $this->postJson(($this->to)('approve', $request))->assertForbidden();
        $this->postJson(($this->to)('withdraw', $request))->assertForbidden();
    }

    Sanctum::actingAs($this->manager->user);
    $this->getJson(($this->to)('index'))->assertOk()->assertJsonCount(2, 'data');
    $this->postJson(($this->to)('approve', $ownRequest))->assertForbidden();
    $this->postJson(($this->to)('refuse', $request), ['note' => 'Busy week'])->assertOk()->assertJsonPath('data.answer_note', 'Busy week')->assertJsonPath('data.can_answer', false);

    Sanctum::actingAs($this->owner->user);
    $this->postJson(($this->to)('store'), ['kind' => 'annual', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-10'])->assertForbidden();
    $this->postJson(($this->to)('approve', $ownRequest))->assertOk();
});

it('is asked for and answered with what it means in the panel', function () {
    StaffTimeOff::add(($this->works)(StaffRole::Receptionist, $this->main), CarbonImmutable::parse('2026-12-11'), CarbonImmutable::parse('2026-12-11'), null, $this->owner, CarbonImmutable::now());
    $asks = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(MyShifts::class)
        ->callAction('askForTimeOff', ['kind' => 'annual', 'starts_on' => '2026-12-11', 'ends_on' => '2027-01-02', 'reason' => 'Holiday'])
        ->assertHasNoActionErrors();

    $request = LeaveRequest::query()->sole();
    Livewire::test(ShiftRequests::class)
        ->assertCanSeeTableRecords([$request])
        ->assertTableActionHidden('approve', $request)
        ->assertTableActionVisible('withdraw', $request);
    expect($request->staff_id)->toBe($asks->id)->and(ShiftRequests::getNavigationBadge())->toBeNull();

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    expect(ShiftRequests::getNavigationBadge())->toBe('1');

    // No week set: every day but Sunday counts, 18 in 2026 and 2 in 2027.
    Livewire::test(ShiftRequests::class)
        ->mountTableAction('approve', $request)
        ->assertMountedActionModalSee(['It takes 20 working days.', '2 annual days more than there are until', '14 annual days left after it until', 'Also off then:'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($request->refresh()->status)->toBe(RequestStatus::Approved)->and(ShiftRequests::getNavigationBadge())->toBeNull();
});

it('can still be answered, not asked, once the gym stops using shifts', function () {
    $request = ($this->ask)($this->hana, '2026-12-10', '2026-12-10');
    HiddenFeature::setTo($this->gym, [Feature::Shifts], $this->owner);

    Sanctum::actingAs($this->hana->user);
    $this->postJson(($this->to)('store'), ['kind' => 'annual', 'starts_on' => '2026-12-15', 'ends_on' => '2026-12-15'])->assertForbidden();

    Sanctum::actingAs($this->manager->user);
    $this->postJson(($this->to)('approve', $request))->assertOk();
});
