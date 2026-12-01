<?php

declare(strict_types=1);

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\PanelUser;
use App\Filament\Staff\Resources\ClassBookings\Pages\ListClassBookings;
use App\Filament\Staff\Resources\GroupClasses\Pages\ViewGroupClass;
use App\Filament\Staff\Resources\GroupClasses\RelationManagers\BookingsRelationManager;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->selam = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $this->class = fn (string $local): GroupClass => GroupClass::factory()->for($this->boxing, 'classType')
        ->create(['branch_id' => $this->main->id, 'trainer_staff_id' => $this->selam->id, 'starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()]);
    $this->member = function (string $name): Member {
        $member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => $name]);
        Membership::factory()->for($member)->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-12-31']);

        return $member;
    };
    $this->booked = fn (GroupClass $groupClass, Member $member): ClassBooking => tap(new ClassBooking, fn (ClassBooking $booking) => $booking->forceFill([
        'organization_id' => $this->gym->id, 'group_class_id' => $groupClass->id, 'member_id' => $member->id, 'status' => ClassBookingStatus::Booked,
    ])->save());
});

it('lets the class\'s trainer mark who came once it has started, and the rest no-shows', function () {
    $groupClass = ($this->class)('2026-12-01 17:30');
    $hana = ($this->booked)($groupClass, ($this->member)('Hana Girma'));
    $dawit = ($this->booked)($groupClass, ($this->member)('Dawit Tesfaye'));
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    app(CurrentStaff::class)->set($this->selam);
    $this->actingAs(PanelUser::query()->findOrFail($this->selam->user_id), 'staff_panel');

    Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $groupClass, 'pageClass' => ViewGroupClass::class])
        ->callTableAction('markCame', $hana)
        ->callTableAction('markTheRestNoShow')
        ->assertNotified('1 member marked a no-show.');

    expect($hana->refresh()->status)->toBe(ClassBookingStatus::Attended)
        ->and($hana->marked_by_staff_id)->toBe($this->selam->id)
        ->and($dawit->refresh()->status)->toBe(ClassBookingStatus::NoShow);
});

it('refuses to mark attendance before the class starts', function () {
    $groupClass = ($this->class)('2026-12-01 19:00');
    $booking = ($this->booked)($groupClass, ($this->member)('Hana Girma'));
    actingAsOrganization($this->gym);

    expect(fn () => $booking->mark(ClassBookingStatus::Attended, $this->selam, CarbonImmutable::now()))->toThrow(ClassRefused::class, 'Who came can be marked once the class has started.')
        ->and(fn () => $groupClass->markTheRestNoShow($this->selam, CarbonImmutable::now()))->toThrow(ClassRefused::class);
});

it('lists a member\'s classes with who came, and finds members who missed classes', function () {
    $hana = ($this->member)('Hana Girma');
    $dawit = ($this->member)('Dawit Tesfaye');
    $missed = [];

    foreach (['2026-11-28 18:00', '2026-11-29 18:00'] as $local) {
        $booking = ($this->booked)(($this->class)($local), $hana);
        $booking->forceFill(['status' => ClassBookingStatus::NoShow, 'marked_at' => CarbonImmutable::parse($local)])->save();
        $missed[] = $booking;
    }

    $came = ($this->booked)(($this->class)('2026-11-30 18:00'), $dawit);
    $came->forceFill(['status' => ClassBookingStatus::Attended, 'marked_at' => CarbonImmutable::now()])->save();
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(ListClassBookings::class)
        ->filterTable('member', $hana->id)
        ->assertCanSeeTableRecords($missed)
        ->assertCanNotSeeTableRecords([$came])
        ->resetTableFilters()
        ->filterTable('status', ClassBookingStatus::Attended->value)
        ->assertCanSeeTableRecords([$came]);

    Livewire::test(ListMembers::class)
        ->filterTable('missed_classes', true)
        ->assertCanSeeTableRecords([$hana])
        ->assertCanNotSeeTableRecords([$dawit]);
});
