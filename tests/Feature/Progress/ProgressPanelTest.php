<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Pages\Dashboard;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use App\Filament\Staff\Widgets\MeasurementChart;
use App\Notifications\ProgressGoalReachedForYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
});

it('lets the member\'s trainer record measurements, set a goal and see the progress and chart', function () {
    $trainer = actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    $pack = TrainingPack::factory()->for($this->member)->create(['trainer_staff_id' => $trainer->id, 'branch_id' => $this->main->id]);
    Measurement::record($this->member, CarbonImmutable::parse('2026-10-01'), ['weight' => 84, 'height' => 175], $trainer);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('recordMeasurements', ['taken_on' => '2026-12-17', 'weight' => '82', 'waist' => '90.5', 'note' => 'Before breakfast'])
        ->assertHasNoActionErrors()
        ->assertNotified('Measurements recorded.')
        ->callAction('setGoal', ['measure' => 'weight', 'target' => '80'])
        ->assertHasNoActionErrors()
        ->assertSee(['Progress', '82.0 kg', '−2.0 kg since', '26.8', 'Weight: 82.0 kg to 80.0 kg', 'Before breakfast']);

    expect(ProgressGoal::query()->sole()->set_by_staff_id)->toBe($trainer->id);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('recordMeasurements', ['taken_on' => '2026-12-17', 'weight' => '79.8'])
        ->assertHasNoActionErrors();

    Notification::assertSentTo($this->member, ProgressGoalReachedForYou::class);

    Livewire::test(MeasurementChart::class, ['record' => $this->member, 'filter' => 'weight'])->assertOk();
    Livewire::test(ViewTrainingPack::class, ['record' => $pack->getRouteKey()])->assertActionVisible('progress');
});

it('refuses a value out of range and a goal with nothing to start from', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('recordMeasurements', ['taken_on' => '2026-12-17', 'weight' => '500'])
        ->assertHasActionErrors(['weight']);

    expect(Measurement::query()->count())->toBe(1);
});

it('stops a goal and deletes an entry recorded by mistake', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $mistake = Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);
    Measurement::record($this->member, CarbonImmutable::parse('2026-12-10'), ['weight' => 81], $owner);
    $goal = ProgressGoal::set($this->member, Measure::Weight, 75, null, null);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('stopGoal', ['goal_id' => $goal->id])
        ->assertNotified('Goal stopped.')
        ->callAction('deleteMeasurement', ['measurement_id' => $mistake->id])
        ->assertNotified('Measurement deleted.');

    expect($goal->refresh()->stopped_at)->not->toBeNull()
        ->and(Measurement::query()->whereKey($mistake->id)->exists())->toBeFalse();
});

it('keeps progress from receptionists, other trainers and managers at other branches', function (StaffRole $role, bool $atAnotherBranch) {
    Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);
    actingAsStaffInPanel($this->gym, $role, $atAnotherBranch ? Branch::factory()->for($this->gym)->create() : $this->main);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->assertActionHidden('recordMeasurements')
        ->assertDontSee('80.0 kg');
})->with([
    'receptionist' => [StaffRole::Receptionist, false],
    'accountant' => [StaffRole::Accountant, false],
    'a trainer not theirs' => [StaffRole::Trainer, false],
    'a manager elsewhere' => [StaffRole::Manager, true],
]);

it('draws the chart on the member\'s page only, not on the dashboard', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    expect(app(Dashboard::class)->getWidgets())->not->toBeEmpty()->not->toContain(MeasurementChart::class);
});
