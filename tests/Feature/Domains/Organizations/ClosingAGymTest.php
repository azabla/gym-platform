<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Enums\SuspensionCause;
use App\Domains\Organizations\Exceptions\GymSuspensionRefused;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymSuspension;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Filament\Staff\PanelUser;
use App\Notifications\GymClosed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->admin = User::factory()->create(['name' => 'Selam Tadesse']);
    $this->admin->makePlatformAdmin();
});

it('closes a gym as a pause that only reopening ends, erasing in 90 days, and tells its owners', function () {
    $this->gym->close($this->admin, 'Owner sold the gym.');

    $this->gym->refresh();
    expect($this->gym->isClosed())->toBeTrue()
        ->and($this->gym->isSuspended())->toBeTrue()
        ->and($this->gym->erase_on->toDateString())->toBe('2027-02-08')
        ->and(GymSuspension::query()->acrossOrganizations()->sole()->cause)->toBe(SuspensionCause::Closed);

    Notification::assertSentTo($this->owner, GymClosed::class, fn (GymClosed $message): bool => $message->databaseType($this->owner) === 'staff_gym_closed');

    expect(fn () => $this->gym->resume($this->admin))->toThrow(GymSuspensionRefused::class, 'reopen it instead')
        ->and(fn () => $this->gym->close($this->admin, 'Again.'))->toThrow(GymSuspensionRefused::class, 'already closed')
        ->and(fn () => $this->gym->suspend($this->admin, 'Pause it.'))->toThrow(GymSuspensionRefused::class, 'already paused');
});

it('turns a pause into the closing, from the day it was paused, and reopening gives memberships back every day', function () {
    actingAsOrganization($this->gym);
    $membership = Membership::factory()->for(Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch'))->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30']);
    $this->gym->suspend($this->admin, 'Unpaid.');
    $this->travelTo(CarbonImmutable::parse('2026-11-15 10:00', 'Africa/Addis_Ababa'));
    $this->gym->close($this->admin, 'Never paid.');
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Africa/Addis_Ababa'));

    $this->gym->reopen($this->admin, 'Paid after all.');

    $this->gym->refresh();
    expect($this->gym->isClosed())->toBeFalse()
        ->and($this->gym->isSuspended())->toBeFalse()
        ->and($this->gym->erase_on)->toBeNull()
        ->and($membership->refresh()->ends_on->toDateString())->toBe('2026-12-10')
        ->and(GymSuspension::query()->acrossOrganizations()->whereNull('resumed_at')->count())->toBe(0);

    expect(fn () => $this->gym->reopen($this->admin))->toThrow(GymSuspensionRefused::class, 'isn\'t closed');
});

it('answers GYM_CLOSED to the gym\'s staff and members, and marks it closed in /me', function () {
    $this->gym->close($this->admin, 'Owner sold the gym.');
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->getJson('/api/v1/organizations/demo-gym/dashboard')
        ->assertForbidden()
        ->assertJsonPath('code', 'GYM_CLOSED');
    $this->getJson('/api/v1/me')->assertJsonPath('data.staff.0.organization.closed', true);
});

it('lets the owner of a closed gym sign in and download its data until it is erased, and nobody else', function () {
    $this->gym->close($this->admin, 'Owner sold the gym.');
    $receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);

    expect(PanelUser::query()->findOrFail($this->owner->user_id)->worksOnlyAtPausedGyms())->toBeFalse()
        ->and(PanelUser::query()->findOrFail($receptionist->user_id)->worksOnlyAtPausedGyms())->toBeTrue();

    $this->actingAs(PanelUser::query()->findOrFail($this->owner->user_id), 'staff_panel');

    $this->get('/staff/demo-gym')->assertForbidden()->assertSee(['This gym is closed on the platform', 'Memberships sold']);
    $csv = $this->get('/closed-gym/demo-gym/payments')->assertOk()->streamedContent();
    expect($csv)->toContain('Receipt');

    $this->actingAs(PanelUser::query()->findOrFail($receptionist->user_id), 'staff_panel');
    $this->get('/closed-gym/demo-gym/members')->assertForbidden();
});

it('stops billing a closed gym', function () {
    $this->gym->close($this->admin, 'Owner sold the gym.');

    expect(Organization::query()->notClosed()->whereKey($this->gym->id)->exists())->toBeFalse();
});
