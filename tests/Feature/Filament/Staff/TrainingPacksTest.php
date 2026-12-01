<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use App\Filament\Staff\Actions\RefundAction;
use App\Filament\Staff\Actions\SellTrainingAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\Payments\Pages\ListPayments;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ListTrainingPacks;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000')]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
});

it('sells training from the member\'s page, warning that they have no valid membership, then takes the payment', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->mountAction(SellTrainingAction::class)
        ->assertSchemaStateSet(['branch_id' => $this->main->id, 'starts_on' => '2026-12-01'])
        ->assertSchemaComponentVisible('no_membership', 'mountedActionSchema0')
        ->fillForm(['training_package_id' => $this->package->id, 'trainer_staff_id' => $this->trainer->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $pack = TrainingPack::query()->sole();

    expect($pack->member_id)->toBe($this->member->id)
        ->and($pack->trainer_staff_id)->toBe($this->trainer->id);

    Livewire::test(ViewTrainingPack::class, ['record' => $pack->getRouteKey()])
        ->assertSee(['Hana Girma', '10 sessions'])
        ->mountAction(TakePaymentAction::class)
        ->assertSchemaStateSet(['amount' => '6000.00'])
        ->fillForm(['amount' => '6,000', 'method' => PaymentMethod::Cash->value])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertActionHidden(RefundAction::class);

    $payment = Payment::query()->sole();

    expect($payment->training_pack_id)->toBe($pack->id)
        ->and(Payment::balanceOf($pack)->balanceDue->isZero())->toBeTrue();

    Livewire::test(ListPayments::class)
        ->filterTable('paid_for', 'training')
        ->assertCanSeeTableRecords([$payment])
        ->assertSee('10 sessions')
        ->filterTable('paid_for', 'membership')
        ->assertCanNotSeeTableRecords([$payment]);
});

it('offers only trainers who work at the branch', function () {
    actingAsOrganization($this->gym);
    $boleTrainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $boleTrainer->assignToBranches($this->bole);

    expect(array_keys(SellTrainingAction::trainersAt($this->main->id)))->toBe([$this->trainer->id])
        ->and(SellTrainingAction::trainersAt($this->bole->id))->toHaveCount(2);
});

it('lets owners and managers cancel training, then refund it', function () {
    $pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id]);
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Payment::receive($pack, Money::of('1,000'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-01'), $owner);

    Livewire::test(ViewTrainingPack::class, ['record' => $pack->getRouteKey()])
        ->callAction('cancel', ['reason' => 'Injured'])
        ->assertHasNoActionErrors()
        ->mountAction(RefundAction::class)
        ->assertSchemaStateSet(['amount' => '1000.00'])
        ->fillForm(['method' => PaymentMethod::Cash->value, 'branch_id' => $this->main->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($pack->refresh()->cancel_reason)->toBe('Injured')
        ->and(Payment::balanceOf($pack)->amountPaid->isZero())->toBeTrue();
});

it('shows a trainer only the training they give, without its money', function () {
    $trainer = actingAsStaffInPanel($this->gym, StaffRole::Trainer);
    $mine = TrainingPack::factory()->for($this->member)->trainedBy($trainer)->create(['training_package_id' => $this->package->id]);
    $theirs = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id]);

    Livewire::test(ListTrainingPacks::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs])
        ->assertTableColumnHidden('price')
        ->assertTableColumnHidden('balance_due');

    Livewire::test(ViewTrainingPack::class, ['record' => $mine->getRouteKey()])
        ->assertDontSee('6,000.00 ETB')
        ->assertActionHidden(TakePaymentAction::class)
        ->assertActionHidden('cancel');

    $this->get(TrainingPackResource::getUrl('view', ['record' => $theirs, 'tenant' => $this->gym]))->assertNotFound();
});

it('shows staff limited to a branch only the training sold there, filtered by status and trainer', function () {
    $atMain = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id]);
    $boleMember = Member::factory()->for($this->bole, 'homeBranch')->create();
    $atBole = TrainingPack::factory()->for($boleMember)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id]);
    $upcoming = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'starts_on' => '2026-12-10']);
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ListTrainingPacks::class)
        ->assertCanSeeTableRecords([$atMain, $upcoming])
        ->assertCanNotSeeTableRecords([$atBole])
        ->filterTable('status', 'upcoming')
        ->assertCanSeeTableRecords([$upcoming])
        ->assertCanNotSeeTableRecords([$atMain])
        ->resetTableFilters()
        ->filterTable('trainer', $this->trainer->id)
        ->assertCanSeeTableRecords([$atMain, $upcoming]);
});

it('filters the training running low or ending soon, for the desk to follow up', function () {
    $plenty = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'sessions_count' => 4]);
    $low = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'sessions_count' => 2]);
    TrainingSession::factory()->create(['training_pack_id' => $low->id, 'status' => TrainingSessionStatus::Booked]);
    $ending = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'starts_on' => '2026-11-01', 'ends_on' => '2026-12-06']);
    $usedUp = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'sessions_count' => 1]);
    TrainingSession::factory()->create(['training_pack_id' => $usedUp->id, 'status' => TrainingSessionStatus::Done]);
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ListTrainingPacks::class)
        ->filterTable('running_low')
        ->assertCanSeeTableRecords([$low, $ending])
        ->assertCanNotSeeTableRecords([$plenty, $usedUp]);
});
