<?php

declare(strict_types=1);

use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\DailyClosingPage;
use App\Reports\DailyClosing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 19:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $today = CarbonImmutable::parse('2026-11-30');
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('3,000')]);
    $member = Member::factory()->for($this->main, 'homeBranch')->create();
    $membership = Membership::sell($member, $plan, $today, $owner);

    Payment::receive($membership, Money::of('2,000'), PaymentMethod::Cash, null, $this->main, $today, $owner);
    Payment::receive($membership, Money::of('500'), PaymentMethod::Telebirr, 'TB1', $this->main, $today, $owner);
    Payment::receive($membership, Money::of('100'), PaymentMethod::Cash, null, $this->main, $today, $owner)->void($owner, 'Twice.');
    Expense::factory()->for($this->gym)->for($this->main)->create(['amount' => Money::of('300'), 'paid_on' => '2026-11-30']);
    CashCount::close($owner, $this->main, Money::of('1,950'), 'Short 50.');
    CheckIn::factory()->for($member)->for($this->main)->create(['checked_in_at' => CarbonImmutable::now()->subHour()]);
    CheckIn::factory()->for($member)->for($this->main)->denied(CheckInDenial::MembershipFrozen)->create(['checked_in_at' => CarbonImmutable::now()->subMinutes(30)]);
});

it('sums up one branch\'s day: money by method, voids, expenses, cash counts, check-ins and sales', function () {
    $figures = (new DailyClosing($this->gym, $this->main, CarbonImmutable::parse('2026-11-30')))->figures();

    expect($figures['taken']['net']->toDecimal())->toBe('2500.00')
        ->and($figures['taken']['by_method']['cash']->toDecimal())->toBe('2000.00')
        ->and($figures['voided']['count'])->toBe(1)
        ->and($figures['expenses']->toDecimal())->toBe('300.00')
        ->and($figures['cash_counts'][0]['difference']->toDecimal())->toBe('-50.00')
        ->and($figures['check_ins'])->toBe(['allowed' => 1, 'denied' => 1])
        ->and($figures['new_members'])->toBe(1)
        ->and($figures['memberships_sold'])->toBe(1);
});

it('shows the day on a page to print, downloads it, and gives it in the staff API', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Accountant);

    Livewire::test(DailyClosingPage::class)
        ->assertSee(['Main', '2,500.00 ETB', '1,950.00 ETB', '300.00 ETB'])
        ->callAction('downloadCsv')
        ->assertFileDownloaded();

    actingAsStaff($this->gym, StaffRole::Manager);
    $rows = csvRowsOf($this->get("/api/v1/organizations/demo-gym/reports/daily-closing?branch_id={$this->main->id}&date=2026-11-30")->assertOk());

    expect($rows)->toContain(['Taken', 'Net', '2500.00'])
        ->and($rows)->toContain(['Check-ins', 'Turned away', '1']);

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson("/api/v1/organizations/demo-gym/reports/daily-closing?branch_id={$this->main->id}")->assertForbidden();
});
