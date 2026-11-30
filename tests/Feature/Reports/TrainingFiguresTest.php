<?php

declare(strict_types=1);

use App\Dashboards\StaffDashboard;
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
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Widgets\GymOverview;
use App\Filament\Staff\Widgets\MoneyOverview;
use App\Reports\DailyClosing;
use App\Reports\PaymentsReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 19:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->today = CarbonImmutable::parse('2026-12-01');
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $member = Member::factory()->for($this->main, 'homeBranch')->create();

    $membership = Membership::sell($member, Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('3,000')]), $this->today, $owner);
    Payment::receive($membership, Money::of('3,000'), PaymentMethod::Cash, null, $this->main, $this->today, $owner);

    $package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000')]);
    $pack = TrainingPack::sell($member, $package, $trainer, $this->main, $this->today, $owner);
    Payment::receive($pack, Money::of('2,000'), PaymentMethod::Cash, null, $this->main, $this->today, $owner);
    TrainingSession::factory()->for($pack, 'pack')->status(TrainingSessionStatus::Done)->create(['starts_at' => CarbonImmutable::parse('2026-12-01 07:00', 'Africa/Addis_Ababa')->utc()]);
});

it('counts training sold, sessions given and money taken for training on the dashboard', function () {
    $dashboard = app(StaffDashboard::class);
    $members = $dashboard->members($this->gym, $this->today, $this->today, null);
    $money = $dashboard->money($this->today, $this->today, null);

    expect($members['training_sold'])->toBe(1)
        ->and($members['sessions_given'])->toBe(1)
        ->and($money['net'])->toEqual(Money::of('5,000'))
        ->and($money['training_net'])->toEqual(Money::of('2,000'));

    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(GymOverview::class)->assertSee(['Training sold', '1 session given']);
    Livewire::test(MoneyOverview::class)->assertSee(['Taken for training', '2,000.00 ETB']);
});

it('adds training to the branch\'s daily closing, and the package to the payments report', function () {
    $figures = (new DailyClosing($this->gym, $this->main, $this->today))->figures();

    expect($figures['training_sold'])->toBe(1)
        ->and($figures['training_taken'])->toEqual(Money::of('2,000'));

    $rows = iterator_to_array((new PaymentsReport(new ReportPeriod($this->gym, $this->today, $this->today)))->rows(), false);

    expect(array_column($rows, 5))->toBe(['Monthly', '10 sessions']);
});

it('leaves training off the dashboard of a gym that doesn\'t sell it', function () {
    $gym = actingAsOrganization(Organization::factory()->create());
    actingAsStaffInPanel($gym, StaffRole::Owner);

    Livewire::test(GymOverview::class)->assertDontSee('Training sold');
    Livewire::test(MoneyOverview::class)->assertDontSee('Taken for training');
});
