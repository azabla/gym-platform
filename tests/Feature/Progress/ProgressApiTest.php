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
use App\Notifications\ProgressGoalReachedForYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->staffRoute = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->myRoute = fn (string $name, array $parameters = []): string => route("api.v1.me.gyms.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('lets the member record their measurements, set a goal, reach it and see where they stand', function () {
    actingAsMember($this->member);

    $this->postJson(($this->myRoute)('measurements.store'), ['taken_on' => '2026-10-01', 'weight' => 84, 'height' => 175])
        ->assertCreated()
        ->assertJsonPath('data.values.weight', 84)
        ->assertJsonPath('data.bmi', 27.4)
        ->assertJsonPath('data.recorded_by', null);

    $goal = $this->postJson(($this->myRoute)('goals.store'), ['measure' => 'weight', 'target' => 80, 'by_on' => '2027-03-01'])
        ->assertCreated()
        ->assertJsonPath('data.start_value', 84)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.set_by', null)
        ->json('data.id');

    $this->postJson(($this->myRoute)('measurements.store'), ['taken_on' => '2026-12-17', 'weight' => '79.9', 'note' => 'Before breakfast'])->assertCreated();

    Notification::assertSentTo($this->member, ProgressGoalReachedForYou::class);

    $this->getJson(($this->myRoute)('progress.show'))
        ->assertOk()
        ->assertJsonPath('data.latest.weight.value', 79.9)
        ->assertJsonPath('data.latest.weight.first_value', 84)
        ->assertJsonPath('data.latest.weight.change', -4.1)
        ->assertJsonPath('data.latest.height.value', 175)
        ->assertJsonPath('data.bmi', 26.1)
        ->assertJsonCount(count(Measure::cases()), 'data.measures')
        ->assertJsonCount(0, 'data.goals');

    $this->getJson(($this->myRoute)('goals.index'))->assertOk()->assertJsonPath('data.0.id', $goal)->assertJsonPath('data.0.status', 'reached')->assertJsonPath('data.0.progress', 1);
    $this->getJson(($this->myRoute)('measurements.index', ['measure' => 'weight']))->assertOk()->assertJsonPath('data.0.taken_on', '2026-10-01')->assertJsonPath('data.1.values.weight', 79.9);
    $this->getJson(($this->myRoute)('measurements.index', ['measure' => 'height']))->assertOk()->assertJsonCount(1, 'data');
});

it('refuses the member\'s measurements and goals the rules refuse, on the field', function (array $body, string $route, string $field) {
    actingAsMember($this->member);
    Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);

    $this->postJson(($this->myRoute)($route), $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'nothing measured' => [['taken_on' => '2026-12-17'], 'measurements.store', 'measures'],
    'out of range' => [['taken_on' => '2026-12-17', 'weight' => 900], 'measurements.store', 'weight'],
    'in the future' => [['taken_on' => '2026-12-18', 'weight' => 80], 'measurements.store', 'taken_on'],
    'nothing to start from' => [['measure' => 'waist', 'target' => 80], 'goals.store', 'measure'],
    'unknown measure' => [['measure' => 'shoe_size', 'target' => 42], 'goals.store', 'measure'],
]);

it('lets the member delete and stop only their own, and stop any goal of theirs', function () {
    $trainer = actingAsStaff($this->gym, StaffRole::Trainer);
    $theirs = Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);
    $byStaff = Measurement::record($this->member, CarbonImmutable::parse('2026-12-02'), ['weight' => 81], $trainer);
    $goal = ProgressGoal::set($this->member, Measure::Weight, 75, null, $trainer);
    $other = Measurement::record(Member::factory()->for($this->main, 'homeBranch')->create(), CarbonImmutable::parse('2026-12-01'), ['weight' => 70], null);
    actingAsMember($this->member);

    $this->deleteJson(($this->myRoute)('measurements.destroy', ['measurement' => $byStaff->id]))->assertForbidden();
    $this->deleteJson(($this->myRoute)('measurements.destroy', ['measurement' => $other->id]))->assertNotFound();
    $this->deleteJson(($this->myRoute)('measurements.destroy', ['measurement' => $theirs->id]))->assertNoContent();
    $this->postJson(($this->myRoute)('goals.stop', ['goal' => $goal->id]))->assertOk()->assertJsonPath('data.status', 'stopped');
    $this->postJson(($this->myRoute)('goals.stop', ['goal' => $goal->id]))->assertUnprocessable();

    expect(Measurement::query()->pluck('id')->all())->toEqualCanonicalizing([$byStaff->id, $other->id]);
});

it('lets a member\'s trainer record measurements and set and stop goals through the staff API', function () {
    $trainer = actingAsStaff($this->gym, StaffRole::Trainer);
    TrainingPack::factory()->for($this->member)->create(['trainer_staff_id' => $trainer->id, 'branch_id' => $this->main->id]);

    $measurement = $this->postJson(($this->staffRoute)('members.measurements.store', ['member' => $this->member->id]), ['taken_on' => '2026-12-17', 'weight' => 82, 'waist' => 90.5])
        ->assertCreated()
        ->assertJsonPath('data.recorded_by.id', $trainer->id)
        ->json('data.id');

    $goal = $this->postJson(($this->staffRoute)('members.goals.store', ['member' => $this->member->id]), ['measure' => 'waist', 'target' => 85])
        ->assertCreated()
        ->assertJsonPath('data.set_by.id', $trainer->id)
        ->assertJsonPath('data.progress', 0)
        ->json('data.id');

    $this->getJson(($this->staffRoute)('members.progress.show', ['member' => $this->member->id]))->assertOk()->assertJsonPath('data.latest.waist.value', 90.5)->assertJsonPath('data.goals.0.id', $goal);
    $this->getJson(($this->staffRoute)('members.measurements.index', ['member' => $this->member->id]))->assertOk()->assertJsonPath('data.0.id', $measurement);
    $this->getJson(($this->staffRoute)('members.goals.index', ['member' => $this->member->id]))->assertOk()->assertJsonCount(1, 'data');
    $this->postJson(($this->staffRoute)('progress-goals.stop', ['progress_goal' => $goal]))->assertOk()->assertJsonPath('data.status', 'stopped');
    $this->deleteJson(($this->staffRoute)('measurements.destroy', ['measurement' => $measurement]))->assertNoContent();
});

it('keeps a member\'s progress from staff who don\'t track them', function (StaffRole $role) {
    $measurement = Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);
    $goal = ProgressGoal::set($this->member, Measure::Weight, 75, null, null);
    actingAsStaff($this->gym, $role);

    $this->getJson(($this->staffRoute)('members.progress.show', ['member' => $this->member->id]))->assertForbidden();
    $this->getJson(($this->staffRoute)('members.measurements.index', ['member' => $this->member->id]))->assertForbidden();
    $this->postJson(($this->staffRoute)('members.measurements.store', ['member' => $this->member->id]), ['taken_on' => '2026-12-17', 'weight' => 80])->assertForbidden();
    $this->postJson(($this->staffRoute)('members.goals.store', ['member' => $this->member->id]), ['measure' => 'weight', 'target' => 70])->assertForbidden();
    $this->postJson(($this->staffRoute)('progress-goals.stop', ['progress_goal' => $goal->id]))->assertForbidden();
    $this->deleteJson(($this->staffRoute)('measurements.destroy', ['measurement' => $measurement->id]))->assertForbidden();
})->with([
    'receptionist' => [StaffRole::Receptionist],
    'accountant' => [StaffRole::Accountant],
    'a trainer not theirs' => [StaffRole::Trainer],
]);

it('lets a trainer delete only what they recorded, and an owner any', function () {
    $trainer = actingAsStaff($this->gym, StaffRole::Trainer);
    TrainingPack::factory()->for($this->member)->create(['trainer_staff_id' => $trainer->id, 'branch_id' => $this->main->id]);
    $byMember = Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 80], null);

    $this->deleteJson(($this->staffRoute)('measurements.destroy', ['measurement' => $byMember->id]))->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Owner);
    $this->deleteJson(($this->staffRoute)('measurements.destroy', ['measurement' => $byMember->id]))->assertNoContent();
});
