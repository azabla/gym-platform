<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026, 10:00.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    Membership::factory()->for($this->member)->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-31']);
});

it('puts a weekly class on the timetable and lists its classes', function () {
    actingAsStaff($this->gym, StaffRole::Manager);

    $this->getJson('/api/v1/organizations/demo-gym/class-types')->assertOk()->assertJsonPath('data.0.name', 'Boxing');

    $id = $this->postJson('/api/v1/organizations/demo-gym/class-schedules', [
        'class_type_id' => $this->boxing->id, 'branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id,
        'weekday' => 3, 'starts_at' => '18:00', 'minutes' => 60, 'capacity' => 20,
    ])
        ->assertCreated()
        ->assertJsonPath('data.starts_at', '18:00')
        ->json('data.id');

    $this->getJson('/api/v1/organizations/demo-gym/group-classes')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.starts_at', '2026-12-02T18:00:00+03:00')
        ->assertJsonPath('data.0.trainer.id', $this->selam->id);

    $this->postJson("/api/v1/organizations/demo-gym/class-schedules/{$id}/stop")->assertOk()->assertJsonPath('data.stopped', true);
    $this->getJson('/api/v1/organizations/demo-gym/group-classes?cancelled=0')->assertJsonCount(0, 'data');
});

it('books a member, changes and cancels a class', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $id = $this->postJson('/api/v1/organizations/demo-gym/group-classes', [
        'class_type_id' => $this->boxing->id, 'branch_id' => $this->main->id, 'starts_at' => '2026-12-05T09:00:00+03:00', 'minutes' => 60, 'capacity' => 1,
    ])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/organizations/demo-gym/group-classes/{$id}/bookings", ['member_id' => $this->member->id])
        ->assertCreated()
        ->assertJsonPath('data.booked', 1)
        ->assertJsonPath('data.bookings.0.status', 'booked');

    $this->patchJson("/api/v1/organizations/demo-gym/group-classes/{$id}", ['capacity' => 0])->assertJsonValidationErrors(['capacity']);
    $this->patchJson("/api/v1/organizations/demo-gym/group-classes/{$id}", ['starts_at' => '2026-12-05T10:00:00+03:00', 'room' => 'Studio 2'])
        ->assertOk()
        ->assertJsonPath('data.starts_at', '2026-12-05T10:00:00+03:00')
        ->assertJsonPath('data.room', 'Studio 2');

    $this->postJson("/api/v1/organizations/demo-gym/group-classes/{$id}/cancel", ['reason' => 'Power cut'])
        ->assertOk()
        ->assertJsonPath('data.cancelled.reason', 'Power cut');
});

it('lets the class\'s trainer take attendance, and nobody else\'s classes', function () {
    $mine = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id, 'starts_at' => CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa')->utc()]);
    $other = GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id]);
    $booking = new ClassBooking;
    $booking->forceFill(['organization_id' => $this->gym->id, 'group_class_id' => $mine->id, 'member_id' => $this->member->id, 'status' => 'booked'])->save();
    Sanctum::actingAs($this->selam->user);

    $this->getJson('/api/v1/organizations/demo-gym/group-classes?from=2026-12-01')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/organizations/demo-gym/group-classes/{$other->id}")->assertForbidden();

    $this->postJson("/api/v1/organizations/demo-gym/class-bookings/{$booking->id}/mark", ['status' => 'attended'])
        ->assertOk()
        ->assertJsonPath('data.bookings.0.status', 'attended');

    $this->postJson("/api/v1/organizations/demo-gym/group-classes/{$mine->id}/cancel", ['reason' => 'x'])->assertForbidden();
});

it('refuses a trainer taken then, naming the field', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    GroupClass::factory()->for($this->boxing, 'classType')->create(['branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id, 'starts_at' => CarbonImmutable::parse('2026-12-05 09:00', 'Africa/Addis_Ababa')->utc()]);

    $this->postJson('/api/v1/organizations/demo-gym/group-classes', [
        'class_type_id' => $this->boxing->id, 'branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id,
        'starts_at' => '2026-12-05T09:30:00+03:00', 'minutes' => 60, 'capacity' => 10,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['trainer_staff_id' => 'The trainer teaches another class at 5 Dec 2026, 09:00.']);

    $this->postJson('/api/v1/organizations/demo-gym/class-schedules', [
        'class_type_id' => $this->boxing->id, 'branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id,
        'weekday' => 6, 'starts_at' => '09:00', 'minutes' => 60, 'capacity' => 20,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['trainer_staff_id' => 'The trainer is taken on 5 Dec 2026. Move what clashes, or choose another trainer.']);
});
