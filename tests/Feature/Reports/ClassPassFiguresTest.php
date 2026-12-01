<?php

declare(strict_types=1);

use App\Dashboards\StaffDashboard;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Widgets\GymOverview;
use App\Filament\Staff\Widgets\MoneyOverview;
use App\Insights\GymInsights;
use App\Reports\DailyClosing;
use App\Reports\PaymentsReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 19:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->today = CarbonImmutable::parse('2026-12-01');
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $member = Member::factory()->for($this->main, 'homeBranch')->create();

    $membership = Membership::sell($member, Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('3,000')]), $this->today, $owner);
    Payment::receive($membership, Money::of('3,000'), PaymentMethod::Cash, null, $this->main, $this->today, $owner);

    $passType = ClassPassType::factory()->for($this->gym)->create(['name' => '10 classes', 'price' => Money::of('1,500')]);
    $pass = ClassPass::sell($member, $passType, $this->main, $owner);
    Payment::receive($pass, Money::of('1,000'), PaymentMethod::Cash, null, $this->main, $this->today, $owner);
});

it('counts class passes sold and money taken for them on the dashboard', function () {
    $dashboard = app(StaffDashboard::class);

    expect($dashboard->members($this->gym, $this->today, $this->today, null)['class_passes_sold'])->toBe(1)
        ->and($dashboard->money($this->today, $this->today, null)['net'])->toEqual(Money::of('4,000'))
        ->and($dashboard->money($this->today, $this->today, null)['class_passes_net'])->toEqual(Money::of('1,000'));

    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(GymOverview::class)->assertSee('Class passes sold');
    Livewire::test(MoneyOverview::class)->assertSee(['Taken for class passes', '1,000.00 ETB']);
});

it('adds class passes to the daily closing, the payments report and revenue by plan', function () {
    $figures = (new DailyClosing($this->gym, $this->main, $this->today))->figures();

    expect($figures['class_passes_sold'])->toBe(1)
        ->and($figures['class_passes_taken'])->toEqual(Money::of('1,000'));

    $rows = iterator_to_array((new PaymentsReport(new ReportPeriod($this->gym, $this->today, $this->today)))->rows(), false);

    expect(array_column($rows, 5))->toBe(['Monthly', '10 classes']);

    $revenue = app(GymInsights::class)->revenue($this->gym, 1, null);

    expect(end($revenue)['by_plan'])->toHaveKey('10 classes')
        ->and(end($revenue)['by_plan']['10 classes'])->toEqual(Money::of('1,000'));
});

it('leaves class passes off the dashboard of a gym that doesn\'t sell them', function () {
    $gym = actingAsOrganization(Organization::factory()->create());
    actingAsStaffInPanel($gym, StaffRole::Owner);

    Livewire::test(GymOverview::class)->assertDontSee('Class passes sold');
    Livewire::test(MoneyOverview::class)->assertDontSee('Taken for class passes');
});
