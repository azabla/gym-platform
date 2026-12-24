<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Notifications\NewTrainingClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'));

    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->tigist = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922 34 56 78']);
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000'), 'sessions_count' => 10]);
    $this->abebe = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->abebe->user->update(['name' => 'Abebe Kebede']);
    $this->abebe->assignToBranches($this->main);
    ChapaAccount::factory()->for($this->gym)->create(['secret_key' => 'CHASECK_TEST-demogymkey']);
});

function myGym(string $route, array $parameters = []): string
{
    return route("api.v1.me.gyms.{$route}", ['organization' => 'demo-gym', ...$parameters]);
}

it('lists the training packages with the trainers at each branch where they are sold', function () {
    actingAsMember($this->tigist);

    $this->getJson(myGym('training-packages.index'))
        ->assertOk()
        ->assertJsonPath('can_buy', true)
        ->assertJsonPath('data.0.name', '10 sessions')
        ->assertJsonPath('data.0.price_per_session.amount_minor', 60000)
        ->assertJsonPath('data.0.branches.0.name', 'Bole')
        ->assertJsonPath('data.0.branches.0.trainers', [])
        ->assertJsonPath('data.0.branches.1.trainers', [['id' => $this->abebe->id, 'name' => 'Abebe Kebede']]);
});

it('buys training with a Chapa link, creating it once paid and telling the trainer', function () {
    actingAsMember($this->tigist);
    fakeChapaCheckout();

    $id = $this->postJson(myGym('training-packages.purchase.store', ['training_package' => $this->package->id]), ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id])
        ->assertCreated()
        ->assertJsonPath('data.training_package.name', '10 sessions')
        ->assertJsonPath('data.trainer.name', 'Abebe Kebede')
        ->assertJsonPath('data.amount.amount_minor', 600000)
        ->assertJsonPath('data.checkout_url', 'https://checkout.chapa.co/checkout/payment/hana123')
        ->json('data.id');

    $this->postJson(myGym('training-packages.purchase.store', ['training_package' => $this->package->id]), ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id])
        ->assertOk()
        ->assertJsonPath('data.id', $id);

    fakeChapaPaid(PaymentLink::query()->acrossOrganizations()->findOrFail($id));

    $this->postJson(myGym('payment-links.check', ['payment_link' => $id]))
        ->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.training_pack_id', TrainingPack::query()->acrossOrganizations()->sole()->id);

    Notification::assertSentTo($this->abebe, NewTrainingClient::class);

    $this->getJson(myGym('training.index'))->assertJsonPath('data.0.balance_due.amount_minor', 0);
});

it('refuses a branch where it isn\'t sold, a trainer who doesn\'t work there, and a gym without Chapa', function () {
    $this->package->makeAvailableOnlyAt($this->main);
    actingAsMember($this->tigist);
    $url = myGym('training-packages.purchase.store', ['training_package' => $this->package->id]);

    $this->postJson($url, ['branch_id' => $this->bole->id, 'trainer_staff_id' => $this->abebe->id])->assertJsonValidationErrors(['branch_id']);

    $notATrainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->postJson($url, ['branch_id' => $this->main->id, 'trainer_staff_id' => $notATrainer->id])->assertJsonValidationErrors(['trainer_staff_id']);

    ChapaAccount::query()->acrossOrganizations()->delete();
    $this->postJson($url, ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id])->assertJsonValidationErrors(['chapa_account']);
});

it('cancels an unpaid plan purchase when the member buys training instead', function () {
    actingAsMember($this->tigist);
    fakeChapaCheckout();
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]);

    $planLink = $this->postJson(myGym('plans.purchase.store', ['plan' => $plan->id]))->assertCreated()->json('data.id');
    $this->postJson(myGym('training-packages.purchase.store', ['training_package' => $this->package->id]), ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id])->assertCreated();

    expect(PaymentLink::query()->acrossOrganizations()->findOrFail($planLink)->status)->toBe(PaymentLinkStatus::Cancelled);
});

it('cancels an unpaid training purchase when the member chooses another branch or buys a plan instead', function () {
    actingAsMember($this->tigist);
    fakeChapaCheckout();
    $this->abebe->assignToBranches($this->main, $this->bole);
    $plan = Plan::factory()->for($this->gym)->create();
    $buyAt = fn (Branch $branch) => $this->postJson(myGym('training-packages.purchase.store', ['training_package' => $this->package->id]), ['branch_id' => $branch->id, 'trainer_staff_id' => $this->abebe->id])->assertCreated()->json('data.id');

    $atMain = $buyAt($this->main);
    $atBole = $buyAt($this->bole);
    $this->postJson(myGym('plans.purchase.store', ['plan' => $plan->id]), ['branch_id' => $this->main->id])->assertCreated();

    expect(PaymentLink::query()->acrossOrganizations()->findMany([$atMain, $atBole])->pluck('status')->all())->toBe([PaymentLinkStatus::Cancelled, PaymentLinkStatus::Cancelled]);
});

it('pays what is owed on training sold at the desk', function () {
    $pack = TrainingPack::factory()->for($this->tigist)->trainedBy($this->abebe)->create(['training_package_id' => $this->package->id, 'price' => Money::of('6,000')]);
    actingAsMember($this->tigist);
    fakeChapaCheckout();

    $id = $this->postJson(myGym('training.payment-link.store', ['training_pack' => $pack->id]))
        ->assertCreated()
        ->assertJsonPath('data.training_pack_id', $pack->id)
        ->assertJsonPath('data.amount.amount_minor', 600000)
        ->json('data.id');

    $this->postJson(myGym('training.payment-link.store', ['training_pack' => $pack->id]))->assertOk()->assertJsonPath('data.id', $id);

    $theirs = TrainingPack::factory()->for(Member::factory()->for($this->main, 'homeBranch'))->create();
    $this->postJson(myGym('training.payment-link.store', ['training_pack' => $theirs->id]))->assertNotFound();
});

it('shows and charges a promo code\'s price for training, recorded on the training once paid', function () {
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'PT25', 'discount' => '25%']);
    $code->coverTraining(Coverage::All);
    actingAsMember($this->tigist);
    fakeChapaCheckout();

    $this->getJson(myGym('training-packages.index').'?promo_code=pt25')
        ->assertOk()
        ->assertJsonPath('data.0.price_with_code.amount_minor', 450000)
        ->assertJsonPath('data.0.your_price.amount_minor', 450000)
        ->assertJsonPath('data.0.your_discount', ['source' => 'promo_code', 'name' => 'PT25']);

    $id = $this->postJson(myGym('training-packages.purchase.store', ['training_package' => $this->package->id]), ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id, 'promo_code' => 'PT25'])
        ->assertCreated()
        ->assertJsonPath('data.amount.amount_minor', 450000)
        ->assertJsonPath('data.list_amount.amount_minor', 600000)
        ->json('data.id');

    fakeChapaPaid(PaymentLink::query()->acrossOrganizations()->findOrFail($id));
    $this->postJson(myGym('payment-links.check', ['payment_link' => $id]))->assertJsonPath('data.status', 'paid');

    $pack = TrainingPack::query()->acrossOrganizations()->sole();

    expect($pack->price)->toEqual(Money::of('4,500'))
        ->and($pack->list_price)->toEqual(Money::of('6,000'))
        ->and($pack->promo_code_id)->toBe($code->id)
        ->and($pack->discount_reason)->toBe('Promo code PT25');
});

it('refuses a code that isn\'t for training, and training a discount makes free', function () {
    PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '20%']);
    $free = PromoCode::factory()->for($this->gym)->create(['code' => 'FREEPT', 'discount' => '100%']);
    $free->coverTraining(Coverage::All);
    actingAsMember($this->tigist);
    $url = myGym('training-packages.purchase.store', ['training_package' => $this->package->id]);

    $this->postJson($url, ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id, 'promo_code' => 'NEWYEAR'])
        ->assertJsonValidationErrors(['promo_code' => 'This promo code isn\'t for 10 sessions training.']);

    $this->postJson($url, ['branch_id' => $this->main->id, 'trainer_staff_id' => $this->abebe->id, 'promo_code' => 'FREEPT'])
        ->assertJsonValidationErrors(['promo_code']);
});
