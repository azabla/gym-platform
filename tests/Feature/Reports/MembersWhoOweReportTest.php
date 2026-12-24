<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('3,000')]);

    $this->hana = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);
    $this->abel = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Abel Tesfaye']);
    $this->paidUp = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Selam Bekele']);

    // Hana paid 1,000 of 3,000 on 5 Nov; Abel paid nothing; Selam paid all.
    $hanas = Membership::sell($this->hana, $plan, CarbonImmutable::parse('2026-11-01'), $owner);
    Payment::receive($hanas, Money::of('1,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-11-05'), $owner);
    Membership::sell($this->abel, $plan, CarbonImmutable::parse('2026-11-10'), $owner);
    $selams = Membership::sell($this->paidUp, $plan, CarbonImmutable::parse('2026-11-01'), $owner);
    Payment::receive($selams, Money::of('3,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-11-01'), $owner);
});

it('lists every member who owes, the most owed first, with the oldest unpaid membership and last payment', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $rows = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/members-who-owe')->assertOk());

    expect($rows)->toHaveCount(3)
        ->and($rows[1])->toBe(['Abel Tesfaye', (string) $this->abel->phone, 'Main', '3000.00', 'ETB', 'Monthly', '2026-11-10', '', '', ''])
        ->and($rows[2])->toBe(['Hana Girma', '+251911223344', 'Main', '2000.00', 'ETB', 'Monthly', '2026-11-01', '2026-11-05', '', '']);

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson('/api/v1/organizations/demo-gym/reports/members-who-owe')->assertForbidden();
});

it('says what is late and due next of the parts members agreed to pay', function () {
    $membershipOf = fn (Member $member): Membership => Membership::query()->where('member_id', $member->id)->sole();
    PaymentAgreement::factory()->about($membershipOf($this->hana))->withParts(['2026-11-20' => '500', '2026-12-05' => '1500'])->create(['agreed_on' => '2026-11-05']);
    PaymentAgreement::factory()->about($membershipOf($this->abel))->withParts(['2026-12-10' => '3000'])->create(['agreed_on' => '2026-11-10']);
    actingAsStaff($this->gym, StaffRole::Accountant);

    $rows = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/members-who-owe')->assertOk());

    expect(array_slice($rows[0], -2))->toBe(['Late', 'Next part due'])
        ->and(array_slice($rows[1], -2))->toBe(['', '2026-12-10'])
        ->and(array_slice($rows[2], -2))->toBe(['500.00', '2026-11-20']);
});

it('filters the members list to those who owe, for the roles that see money', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(ListMembers::class)
        ->filterTable('owes', true)
        ->assertCanSeeTableRecords([$this->hana, $this->abel])
        ->assertCanNotSeeTableRecords([$this->paidUp]);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->branch);
    Livewire::test(ListMembers::class)->assertTableFilterHidden('owes');
});
