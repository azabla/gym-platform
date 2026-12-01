<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Resources\GroupClasses\Pages\ListGroupClasses;
use App\Filament\Staff\Resources\GroupClasses\Pages\ViewGroupClass;
use App\Filament\Staff\Resources\GroupClasses\RelationManagers\BookingsRelationManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->groupClass = GroupClass::factory()->for($boxing, 'classType')->create(['branch_id' => $this->main->id, 'capacity' => 1, 'starts_at' => CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa')->utc()]);
    $this->member = function (string $name): Member {
        $member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => $name]);
        Membership::factory()->for($member)->create(['starts_on' => '2026-11-15', 'ends_on' => '2026-12-14']);

        return $member;
    };
});

it('books members at the desk, putting the second on the waiting list, and gives up a place', function () {
    $hana = ($this->member)('Hana Girma');
    $dawit = ($this->member)('Dawit Tesfaye');
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    $manager = Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $this->groupClass, 'pageClass' => ViewGroupClass::class])
        ->callTableAction('bookMember', data: ['member_id' => $hana->id])
        ->assertHasNoTableActionErrors()
        ->callTableAction('bookMember', data: ['member_id' => $dawit->id])
        ->assertNotified('The class is full: on the waiting list.')
        ->assertSee('1 of 1 places taken, 1 waiting.');

    $hanasPlace = ClassBooking::query()->where('member_id', $hana->id)->sole();
    $manager->callTableAction('cancelBooking', $hanasPlace);

    expect(ClassBooking::query()->where('member_id', $dawit->id)->sole()->status)->toBe(ClassBookingStatus::Booked);

    Livewire::test(ListGroupClasses::class)->assertSee('1/1');
});

it('refuses a member whose membership doesn\'t include the class', function () {
    $noMembership = Member::factory()->for($this->main, 'homeBranch')->create();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);

    Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $this->groupClass, 'pageClass' => ViewGroupClass::class])
        ->callTableAction('bookMember', data: ['member_id' => $noMembership->id])
        ->assertNotified('No valid membership or class pass that day includes this class at this branch.');

    expect(ClassBooking::query()->count())->toBe(0);
});
