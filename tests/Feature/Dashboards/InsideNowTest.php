<?php

declare(strict_types=1);

use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Widgets\GymOverview;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 18:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);

    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse("2026-11-29 {$time}", 'Africa/Addis_Ababa')->utc();
    $hana = Member::factory()->for($this->main, 'homeBranch')->create();
    $abel = Member::factory()->for($this->main, 'homeBranch')->create();

    // Hana twice within 90 minutes counts once; Abel came at 16:00, too long ago; a denial doesn't count.
    CheckIn::factory()->for($hana)->for($this->main)->create(['checked_in_at' => $at('17:00')]);
    CheckIn::factory()->for($hana)->for($this->main)->create(['checked_in_at' => $at('17:40')]);
    CheckIn::factory()->for($abel)->for($this->main)->create(['checked_in_at' => $at('16:00')]);
    CheckIn::factory()->for($abel)->for($this->bole)->denied(CheckInDenial::MembershipExpired)->create(['checked_in_at' => $at('17:50')]);
    CheckIn::factory()->for(Member::factory()->for($this->bole, 'homeBranch'))->for($this->bole)->create(['checked_in_at' => $at('17:55')]);
});

it('counts the members let in during the last 90 minutes once each, by branch', function () {
    expect(CheckIn::insideNow(null))->toBe([$this->main->id => 1, $this->bole->id => 1])
        ->and(CheckIn::insideNow([$this->bole->id]))->toBe([$this->bole->id => 1]);
});

it('shows it on the dashboard and in the staff API dashboard', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(GymOverview::class)->assertSee(['In now, about', 'Let in during the last 90 minutes']);

    actingAsStaff($this->gym, StaffRole::Owner);

    $this->getJson('/api/v1/organizations/demo-gym/dashboard')
        ->assertOk()
        ->assertJsonPath('data.inside_now.total', 2)
        ->assertJsonPath('data.inside_now.branches.0.name', 'Bole')
        ->assertJsonPath('data.inside_now.branches.0.inside', 1);
});
