<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Pages\MyEarnings;
use App\Filament\Staff\Pages\TrainerPay;
use App\Filament\Staff\PanelUser;
use App\Reports\ReportPeriod;
use App\Reports\TrainerPayReport;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->abebe = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->abebe->user->update(['name' => 'Abebe Kebede']);
    $this->pack = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->trainedBy($this->abebe)->create([
        'price' => Money::of('6,000'), 'sessions_count' => 10,
    ]);
    $this->markedSession = function (string $local, TrainingSessionStatus $status = TrainingSessionStatus::Done): TrainingSession {
        $session = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()]);
        $status === TrainingSessionStatus::Done ? $session->markDone($this->abebe, CarbonImmutable::now()) : $session->markNoShow($this->abebe, CarbonImmutable::now());

        return $session;
    };
});

it('lets an owner set a trainer\'s pay and see what they earned this month', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(TrainerPay::class)
        ->assertCanSeeTableRecords([$this->abebe])
        ->assertSee('Not set')
        ->callTableAction('setRate', $this->abebe, ['kind' => TrainerRateKind::Percent->value, 'percent' => 40])
        ->assertHasNoTableActionErrors();

    ($this->markedSession)('2026-12-02 07:00');
    ($this->markedSession)('2026-12-03 07:00', TrainingSessionStatus::NoShow);
    ($this->markedSession)('2026-11-20 07:00');

    Livewire::test(TrainerPay::class)
        ->assertSee(['40% of the price', '480.00 ETB'])
        ->assertSee('Earned 480.00 ETB for 2 sessions in')
        ->filterTable('month', '2026-11')
        ->assertSee('240.00 ETB');
});

it('records a trainer\'s pay as a Salaries expense paid to them', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    TrainerRate::setFor($this->abebe, TrainerRateKind::PerSession, Money::of('250'), $owner);
    ($this->markedSession)('2026-12-02 07:00');
    ($this->markedSession)('2026-12-03 07:00');

    Livewire::test(TrainerPay::class)
        ->mountTableAction('recordPayout', $this->abebe)
        ->assertTableActionDataSet(['amount' => '500.00', 'paid_on' => '2026-12-10'])
        ->setTableActionData(['method' => PaymentMethod::Cash->value])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $expense = Expense::query()->sole();

    expect($expense->amount)->toEqual(Money::of('500'))
        ->and($expense->payee)->toBe('Abebe Kebede')
        ->and($expense->category->default_key)->toBe(DefaultExpenseCategory::Salaries)
        ->and($expense->branch_id)->toBeNull();
});

it('keeps trainer pay from trainers and receptionists, and shows a manager the trainers at their branches', function () {
    $boleTrainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $boleTrainer->assignToBranches($this->bole);
    $this->abebe->assignToBranches($this->main);

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    Livewire::test(TrainerPay::class)
        ->assertCanSeeTableRecords([$this->abebe])
        ->assertCanNotSeeTableRecords([$boleTrainer]);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    $this->get(TrainerPay::getUrl(['tenant' => $this->gym]))->assertForbidden();

    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    $this->get(TrainerPay::getUrl(['tenant' => $this->gym]))->assertForbidden();
});

it('shows a trainer their own sessions and earnings for the month', function () {
    actingAsOrganization($this->gym);
    TrainerRate::setFor($this->abebe, TrainerRateKind::PerSession, Money::of('250'), Staff::factory()->for($this->gym)->owner()->create());
    $mine = ($this->markedSession)('2026-12-02 07:00');
    $lastMonth = ($this->markedSession)('2026-11-20 07:00');
    $other = TrainingSession::factory()->for(TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch')), 'pack')->status(TrainingSessionStatus::Done)->create(['starts_at' => CarbonImmutable::parse('2026-12-02 09:00', 'Africa/Addis_Ababa')]);

    actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    app(CurrentStaff::class)->set($this->abebe);
    $this->actingAs(PanelUser::query()->findOrFail($this->abebe->user_id), 'staff_panel');

    Livewire::test(MyEarnings::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$lastMonth, $other])
        ->assertSee('Earned 250.00 ETB for 1 session in');

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->get(MyEarnings::getUrl(['tenant' => $this->gym]))->assertForbidden();
});

it('downloads the month\'s trainer pay as CSV', function () {
    actingAsOrganization($this->gym);
    TrainerRate::setFor($this->abebe, TrainerRateKind::Percent, 40, Staff::factory()->for($this->gym)->owner()->create());
    ($this->markedSession)('2026-12-02 07:00');

    $rows = iterator_to_array((new TrainerPayReport(new ReportPeriod($this->gym, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'))))->rows(), false);

    expect($rows)->toBe([['Abebe Kebede', '40% of the price', '1', '0', '240.00', 'ETB']]);
});
