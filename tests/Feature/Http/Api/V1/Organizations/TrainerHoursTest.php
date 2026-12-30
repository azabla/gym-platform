<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['branch_id' => $this->main->id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
});

it('lets a manager set a trainer\'s week, and anyone see it', function () {
    actingAsStaff($this->gym, StaffRole::Manager);

    $this->putJson("/api/v1/organizations/demo-gym/trainers/{$this->trainer->id}/hours", ['hours' => [
        ['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '09:00'],
    ]])
        ->assertOk()
        ->assertJsonPath('data.0.starts_at', '07:00');

    $this->putJson("/api/v1/organizations/demo-gym/trainers/{$this->trainer->id}/hours", ['hours' => [
        ['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '09:00'],
        ['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '08:00', 'ends_at' => '10:00'],
    ]])->assertJsonValidationErrors(['hours']);

    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson("/api/v1/organizations/demo-gym/trainers/{$this->trainer->id}/hours")->assertOk()->assertJsonCount(1, 'data');
    $this->putJson("/api/v1/organizations/demo-gym/trainers/{$this->trainer->id}/hours", ['hours' => []])->assertForbidden();
});

it('gives the trainer\'s free times for booking, in the staff app and the members app', function () {
    TrainerHour::setFor($this->trainer, [['weekday' => 3, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '09:00']]);
    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson("/api/v1/organizations/demo-gym/training-packs/{$this->pack->id}/free-times?date=2026-12-02&minutes=60")
        ->assertOk()
        ->assertExactJson(['data' => ['2026-12-02T07:00:00+03:00', '2026-12-02T07:30:00+03:00', '2026-12-02T08:00:00+03:00']]);

    actingAsMember($this->member);

    $this->getJson(route('api.v1.me.gyms.training.free-times', ['organization' => 'demo-gym', 'training_pack' => $this->pack->id, 'date' => '2026-12-02', 'minutes' => 90]))
        ->assertOk()
        ->assertExactJson(['data' => ['2026-12-02T07:00:00+03:00', '2026-12-02T07:30:00+03:00']]);

    $this->postJson(route('api.v1.me.gyms.training.sessions.store', ['organization' => 'demo-gym', 'training_pack' => $this->pack->id]), ['starts_at' => '2026-12-02T09:00:00+03:00', 'minutes' => 60])
        ->assertJsonValidationErrors(['starts_at']);
});

it('has a trainer ask for time off at a gym with shifts', function () {
    $timeOff = TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-03'), 'Sick', $this->trainer, CarbonImmutable::now());
    Sanctum::actingAs($this->trainer->user);

    $this->postJson('/api/v1/organizations/demo-gym/trainer-time-off', ['trainer_staff_id' => $this->trainer->id, 'starts_on' => '2026-12-08', 'ends_on' => '2026-12-08'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Ask for time off, and an owner or manager approves it.');
    $this->deleteJson("/api/v1/organizations/demo-gym/trainer-time-off/{$timeOff->id}")->assertForbidden();
    $this->getJson('/api/v1/organizations/demo-gym/trainer-time-off')->assertOk()->assertJsonPath('data.0.reason', 'Sick');
});

it('lets a trainer add time off at a gym without shifts, cancelling their sessions on it, and remove it', function () {
    HiddenFeature::setTo($this->gym, [Feature::Shifts], Staff::factory()->for($this->gym)->owner()->create());
    TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse('2026-12-03 07:00', 'Africa/Addis_Ababa')->utc()]);
    Sanctum::actingAs($this->trainer->user);

    $id = $this->postJson('/api/v1/organizations/demo-gym/trainer-time-off', ['trainer_staff_id' => $this->trainer->id, 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03', 'reason' => 'Sick'])
        ->assertCreated()
        ->assertJsonPath('data.cancelled_sessions', 1)
        ->json('data.id');

    $this->getJson('/api/v1/organizations/demo-gym/trainer-time-off')->assertOk()->assertJsonPath('data.0.reason', 'Sick')->assertJsonPath('data.0.kind', 'other');

    // Why someone is off is not for everyone.
    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson('/api/v1/organizations/demo-gym/trainer-time-off')->assertOk()->assertJsonPath('data.0.starts_on', '2026-12-03')->assertJsonPath('data.0.reason', null)->assertJsonPath('data.0.kind', null);
    Sanctum::actingAs($this->trainer->user);

    $other = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->postJson('/api/v1/organizations/demo-gym/trainer-time-off', ['trainer_staff_id' => $other->id, 'starts_on' => '2026-12-03', 'ends_on' => '2026-12-03'])->assertForbidden();

    $this->deleteJson("/api/v1/organizations/demo-gym/trainer-time-off/{$id}")->assertNoContent();

    expect(TrainerTimeOff::query()->count())->toBe(0);
});
