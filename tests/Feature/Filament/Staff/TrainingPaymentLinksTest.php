<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Actions\CreatePaymentLinkAction;
use App\Filament\Staff\Actions\SendPaymentLinkAction;
use App\Filament\Staff\Resources\PaymentLinks\Pages\ListPaymentLinks;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ListTrainingPacks;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Tigist Haile', 'phone' => '0922 34 56 78']);
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000')]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->trainer->user->update(['name' => 'Abebe Kebede']);
    $this->pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'price' => Money::of('6,000')]);
    ChapaAccount::factory()->for($this->gym)->create();
});

it('creates a link for what is owed on training from its page, and texts it to the member', function () {
    fakeChapaCheckout();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ViewTrainingPack::class, ['record' => $this->pack->getRouteKey()])
        ->mountAction(CreatePaymentLinkAction::class)
        ->assertSchemaStateSet(['amount' => '6000.00', 'branch_id' => $this->main->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $paymentLink = PaymentLink::query()->sole();

    expect($paymentLink->training_pack_id)->toBe($this->pack->id)
        ->and($paymentLink->status)->toBe(PaymentLinkStatus::Pending);

    Livewire::test(ViewTrainingPack::class, ['record' => $this->pack->getRouteKey()])
        ->assertActionVisible(SendPaymentLinkAction::class)
        ->callAction(SendPaymentLinkAction::class)
        ->assertHasNoActionErrors();

    expect($paymentLink->refresh()->sms_sent_at)->not->toBeNull();
});

it('lists links paying and buying training, and training bought in the app', function () {
    fakeChapaCheckout();
    actingAsOrganization($this->gym);
    $paying = PaymentLink::openForTraining($this->pack, Money::of('6,000'), $this->main, null, ChapaAccount::query()->sole(), 'https://gym.test/callback');
    $buying = PaymentLink::openToBuyTraining(Member::factory()->for($this->main, 'homeBranch')->create(), $this->package, $this->trainer, $this->main, ChapaAccount::query()->sole(), 'https://gym.test/callback');
    $inApp = TrainingPack::buyInApp($this->member, $this->package, $this->trainer, $this->main, CarbonImmutable::parse('2026-12-01'));
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListPaymentLinks::class)
        ->assertSee(['10 sessions training', 'Buying 10 sessions with Abebe Kebede'])
        ->filterTable('for', 'buying_training')
        ->assertCanSeeTableRecords([$buying])
        ->assertCanNotSeeTableRecords([$paying])
        ->filterTable('for', 'training')
        ->assertCanSeeTableRecords([$paying])
        ->assertCanNotSeeTableRecords([$buying]);

    Livewire::test(ListTrainingPacks::class)
        ->filterTable('sold_in_app', true)
        ->assertCanSeeTableRecords([$inApp])
        ->assertCanNotSeeTableRecords([$this->pack]);
});

it('opens a link for training in the staff app', function () {
    fakeChapaCheckout();
    actingAsOrganization($this->gym);
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson("/api/v1/organizations/demo-gym/training-packs/{$this->pack->id}/payment-link", ['branch_id' => $this->main->id, 'amount' => '2,000'])
        ->assertCreated()
        ->assertJsonPath('data.training_pack.package', '10 sessions')
        ->assertJsonPath('data.membership', null)
        ->assertJsonPath('data.amount.amount_minor', 200000);

    $this->postJson("/api/v1/organizations/demo-gym/training-packs/{$this->pack->id}/payment-link", ['branch_id' => $this->main->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['training_pack']);
});
