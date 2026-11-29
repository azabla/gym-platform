<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\Reports;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create();
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->desk = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->desk->user->update(['name' => 'Tigist Desk']);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('5,000')]);
    $day = CarbonImmutable::parse('2026-11-30');

    $hana = Membership::sell(Member::factory()->for($this->branch, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-11-01'), $owner);
    $abel = Membership::sell(Member::factory()->for($this->branch, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-11-01'), $owner);

    // Tigist: 3,000 + 1,000 cash, then a 500 cash refund; a 1,000 cash payment she voided; 2,000 by Telebirr.
    Payment::receive($hana, Money::of('3,000'), PaymentMethod::Cash, null, $this->branch, $day, $this->desk);
    Payment::receive($abel, Money::of('1,000'), PaymentMethod::Cash, null, $this->branch, $day, $this->desk);
    Payment::receive($abel, Money::of('1,000'), PaymentMethod::Cash, null, $this->branch, $day, $this->desk)->void($owner, 'Typed twice.');
    Payment::receive($hana, Money::of('2,000'), PaymentMethod::Telebirr, 'TB123', $this->branch, $day, $this->desk);
    $abel->cancel($owner, 'Moved away.');
    Payment::refund($abel->refresh(), Money::of('500'), PaymentMethod::Cash, null, $this->branch, $day, $this->desk);
});

it('gives each staff member\'s takings by method, with refunds, voids and the net', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $rows = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/takings-by-staff?from=2026-11-30&to=2026-11-30')->assertOk());

    expect($rows)->toContain(['Tigist Desk', 'Cash', '2', '4000.00', '500.00', '1000.00', '3500.00', 'ETB'])
        ->and($rows)->toContain(['Tigist Desk', 'telebirr', '1', '2000.00', '0.00', '0.00', '2000.00', 'ETB']);

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson('/api/v1/organizations/demo-gym/reports/takings-by-staff')->assertForbidden();
});

it('downloads from the Reports page', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(Reports::class)
        ->callAction(TestAction::make('downloadTakingsByStaff')->schemaComponent('downloadTakingsByStaff', 'content'), ['from' => '2026-11-30', 'to' => '2026-11-30'])
        ->assertFileDownloaded();
});
