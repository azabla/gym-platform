<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymSuspension;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Admin\AdminUser;
use App\Filament\Admin\Resources\Gyms\Pages\ListGyms;
use App\Filament\Admin\Resources\Gyms\Pages\ViewGym;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->withAuthenticatorApp()->create(['name' => 'Selam Tadesse', 'phone' => '+251911000000']);
    $this->admin->makePlatformAdmin();
    $this->actingAs(AdminUser::query()->findOrFail($this->admin->id), 'admin_panel');
    Filament::setCurrentPanel('admin');

    $this->gym = Organization::factory()->create(['name' => 'Demo Gym']);
});

it('pauses a gym with a reason and resumes it, showing who did it in its history', function () {
    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertActionHidden('resume')
        ->callAction('pause', ['reason' => 'Hasn\'t paid for November.'])
        ->assertNotified('Gym paused.');

    expect($this->gym->refresh()->isSuspended())->toBeTrue()
        ->and(GymSuspension::query()->acrossOrganizations()->sole()->suspended_by_user_id)->toBe($this->admin->id);

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertSee('Hasn\'t paid for November.')
        ->assertActionHidden('pause')
        ->callAction('resume', ['note' => 'Paid on 2 December'])
        ->assertNotified('Gym resumed.');

    expect($this->gym->refresh()->isSuspended())->toBeFalse();

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertSee('by Selam Tadesse: Hasn\'t paid for November. · Resumed');
});

it('needs a reason to pause a gym', function () {
    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->callAction('pause', ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($this->gym->refresh()->isSuspended())->toBeFalse();
});

it('shows and filters paused gyms in the list', function () {
    $paused = Organization::factory()->create(['name' => 'Paused Gym']);
    $paused->suspend($this->admin, 'Closed for renovation');

    Livewire::test(ListGyms::class)
        ->assertSee('Paused')
        ->filterTable('status', 'paused')
        ->assertCanSeeTableRecords([$paused])
        ->assertCanNotSeeTableRecords([$this->gym])
        ->filterTable('status', 'active')
        ->assertCanSeeTableRecords([$this->gym])
        ->assertCanNotSeeTableRecords([$paused]);
});

it('says before resuming how long the gym was shut and how many memberships get the days back', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym->update(['timezone' => 'Africa/Addis_Ababa']);
    $this->gym->suspend($this->admin, 'Renovation.');
    actingAsOrganization($this->gym);
    Membership::factory()->for(Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch'))->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30']);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Africa/Addis_Ababa'));

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->mountAction('resume')
        ->assertMountedActionModalSee('It was shut for 10 days, so 1 membership will be extended');
});

it('closes a gym once its address is typed, shows it closed, and reopens it', function () {
    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->callAction('close', ['reason' => 'Owner sold the gym.', 'confirm' => 'wrong'])
        ->assertHasActionErrors(['confirm']);

    expect($this->gym->refresh()->isClosed())->toBeFalse();

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->callAction('close', ['reason' => 'Owner sold the gym.', 'confirm' => $this->gym->slug])
        ->assertNotified('Gym closed. Its owners were told.');

    expect($this->gym->refresh()->isClosed())->toBeTrue();

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertActionHidden('resume')
        ->assertActionHidden('close')
        ->assertSee('Stopped for good and no longer billed')
        ->callAction('reopen', ['note' => 'Changed their mind.'])
        ->assertNotified('Gym reopened.');

    expect($this->gym->refresh()->isClosed())->toBeFalse();

    Livewire::test(ListGyms::class)->filterTable('status', 'closed')->assertCanNotSeeTableRecords([$this->gym]);
});
