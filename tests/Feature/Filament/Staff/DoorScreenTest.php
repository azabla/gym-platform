<?php

declare(strict_types=1);

use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Pages\DoorScreen;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse("2026-11-30 {$time}", 'Africa/Addis_Ababa')->utc();

    CheckIn::factory()->for(Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']))->for($this->main)->create(['checked_in_at' => $at('17:30')]);
    CheckIn::factory()->for(Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Abel Tesfaye']))->for($this->main)
        ->denied(CheckInDenial::MembershipExpired)->create(['checked_in_at' => $at('17:45')]);
    CheckIn::factory()->for(Member::factory()->for($this->bole, 'homeBranch')->create(['full_name' => 'Selam Bekele']))->for($this->bole)->create(['checked_in_at' => $at('17:50')]);
});

it('shows the latest check-ins at the branch with let in or turned away, today\'s count and who is in now', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(DoorScreen::class)
        ->assertSet('branch', $this->main->id)
        ->assertSeeInOrder(['Abel Tesfaye', 'Turned away', 'Membership expired', 'Hana Girma', 'Let in'])
        ->assertDontSee('Selam Bekele')
        ->assertSee(['let in today', 'in now, about']);
});

it('shows every branch of the staff member\'s, and only theirs', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(DoorScreen::class)
        ->assertSee(['Selam Bekele', 'Hana Girma'])
        ->set('branch', $this->bole->id)
        ->assertSee('Selam Bekele')
        ->assertDontSee('Hana Girma');

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(DoorScreen::class, ['branch' => $this->bole->id])->assertDontSee('Selam Bekele');
});
