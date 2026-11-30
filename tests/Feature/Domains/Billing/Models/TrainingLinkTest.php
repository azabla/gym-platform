<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'));

    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->tigist = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Tigist Haile']);
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000'), 'sessions_count' => 10, 'valid_days' => 60]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->chapaAccount = ChapaAccount::factory()->for($this->gym)->create(['secret_key' => 'CHASECK_TEST-demogymkey']);
    $this->atTheGym = fn (Closure $do): mixed => app(CurrentOrganization::class)->run($this->gym, $do);
});

function buyTraining(): PaymentLink
{
    fakeChapaCheckout();

    return (test()->atTheGym)(fn (): PaymentLink => PaymentLink::openToBuyTraining(
        test()->tigist, test()->package, test()->trainer, test()->main, test()->chapaAccount, 'https://gym.test/callback',
    ));
}

function payTrainingLink(PaymentLink $paymentLink): PaymentLink
{
    fakeChapaPaid($paymentLink);

    return (test()->atTheGym)(function () use ($paymentLink): PaymentLink {
        $paymentLink->check(test()->chapaAccount);

        return $paymentLink;
    });
}

it('opens a link to buy training at its price, naming it for Chapa, and creates nothing until it is paid', function () {
    $paymentLink = buyTraining();

    expect($paymentLink)
        ->status->toBe(PaymentLinkStatus::Pending)
        ->training_package_id->toBe($this->package->id)
        ->trainer_staff_id->toBe($this->trainer->id)
        ->training_pack_id->toBeNull()
        ->and($paymentLink->amount)->toEqual(Money::of('6,000'))
        ->and($paymentLink->description())->toBe('10 sessions training')
        ->and(TrainingPack::query()->acrossOrganizations()->count())->toBe(0);

    Http::assertSent(fn ($request): bool => ($request['customization']['description'] ?? null) === '10 sessions training');
});

it('sells the training from today, with the trainer chosen, once Chapa confirms the payment', function () {
    $paymentLink = payTrainingLink(buyTraining());

    $pack = TrainingPack::query()->acrossOrganizations()->sole();
    $payment = Payment::query()->acrossOrganizations()->sole();

    expect($paymentLink->status)->toBe(PaymentLinkStatus::Paid)
        ->and($paymentLink->training_pack_id)->toBe($pack->id)
        ->and($pack->trainer_staff_id)->toBe($this->trainer->id)
        ->and($pack->starts_on->toDateString())->toBe('2026-12-01')
        ->and($pack->sold_in_app)->toBeTrue()
        ->and($pack->sold_by_staff_id)->toBeNull()
        ->and($payment->training_pack_id)->toBe($pack->id)
        ->and($payment->method)->toBe(PaymentMethod::Chapa)
        ->and(ActivityRecord::query()->acrossOrganizations()->where('action', ActivityAction::TrainingPackSold)->sole()->staff_id)->toBeNull();
});

it('needs a refund when the trainer no longer trains at the branch by the time the payment comes', function () {
    $paymentLink = buyTraining();
    $this->trainer->delete();

    payTrainingLink($paymentLink);

    expect($paymentLink->status)->toBe(PaymentLinkStatus::RefundNeeded)
        ->and(TrainingPack::query()->acrossOrganizations()->count())->toBe(0);
});

it('pays what is owed on training sold at the desk, one open link at a time', function () {
    $pack = (fn (): TrainingPack => TrainingPack::factory()->for($this->tigist)->trainedBy($this->trainer)->create(['training_package_id' => $this->package->id, 'price' => Money::of('6,000')]))();
    fakeChapaCheckout();

    $paymentLink = ($this->atTheGym)(fn (): PaymentLink => PaymentLink::openForTraining($pack, Money::of('2,000'), $this->main, null, $this->chapaAccount, 'https://gym.test/callback'));

    expect(($this->atTheGym)(fn () => PaymentLink::refusalToOpenForTraining($pack, Money::of('1,000')))?->getMessage())
        ->toBe('This training already has an open payment link. Cancel it to create a new one.');

    payTrainingLink($paymentLink);

    expect($paymentLink->status)->toBe(PaymentLinkStatus::Paid)
        ->and(($this->atTheGym)(fn () => Payment::balanceOf($pack)->balanceDue))->toEqual(Money::of('4,000'))
        ->and(($this->atTheGym)(fn () => PaymentLink::refusalToOpenForTraining($pack, Money::of('4,001')))?->field)->toBe('amount');
});

it('lets a member have one open purchase at a time, a plan or training', function () {
    buyTraining();

    expect(fn () => buyTraining())->toThrow(QueryException::class);
});
