<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly']);
    $member = fn (string $name, string $startsOn, string $endsOn): Member => tap(
        Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => $name]),
        fn (Member $member) => Membership::factory()->for($member)->for($plan)->create(['starts_on' => $startsOn, 'ends_on' => $endsOn]),
    );

    $this->lapsed = $member('Hana Girma', '2026-09-11', '2026-10-10');      // ended 51 days ago
    $this->tooRecent = $member('Abel Tesfaye', '2026-10-21', '2026-11-20'); // ended 10 days ago
    $this->tooLongAgo = $member('Selam Bekele', '2026-06-01', '2026-06-30');
    $this->renewed = $member('Dawit Alemu', '2026-09-11', '2026-10-10');
    Membership::factory()->for($this->renewed)->for($plan)->create(['starts_on' => '2026-10-11', 'ends_on' => '2026-11-10']);

    CheckIn::factory()->for($this->lapsed)->for($this->branch)->count(3)->create(['checked_in_at' => CarbonImmutable::parse('2026-10-01 07:00', 'Africa/Addis_Ababa')->utc()]);
});

it('lists members whose last membership ended 30 to 90 days ago, with their visits in its last month', function () {
    actingAsStaff($this->gym, StaffRole::Manager);

    $rows = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/lapsed-members')->assertOk());

    expect($rows)->toHaveCount(2)
        ->and($rows[1])->toBe(['Hana Girma', (string) $this->lapsed->phone, 'Main', 'Monthly', '2026-10-10', '51', '3']);

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson('/api/v1/organizations/demo-gym/reports/lapsed-members')->assertForbidden();
});

it('filters the members list to those to win back', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->branch);

    Livewire::test(ListMembers::class)
        ->filterTable('lapsed', true)
        ->assertCanSeeTableRecords([$this->lapsed])
        ->assertCanNotSeeTableRecords([$this->tooRecent, $this->tooLongAgo, $this->renewed]);
});
