<?php

declare(strict_types=1);

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/*
 * What members see and can start in the app, and the public sign-up page,
 * at a gym whose platform plan leaves features out (ADR 0081).
 */

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]);
    $this->my = fn (string $route, array $parameters = []): string => route("api.v1.me.gyms.{$route}", ['organization' => 'demo-gym', ...$parameters]);
    $this->putOn = fn (Feature ...$features) => GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including(array_values($features))->create()));
    $this->inTheGym = fn (Closure $do): mixed => app(CurrentOrganization::class)->run($this->gym, $do);
});

it('tells the app which features to show for each gym', function () {
    Measurement::factory()->for($this->member)->create();
    actingAsMember($this->member);
    $this->getJson(route('api.v1.me.gyms.index'))->assertJsonPath('data.0.features', ['classes', 'training', 'progress', 'invoices', 'online_payments', 'offers']);

    ($this->putOn)(Feature::Classes, Feature::Shop);

    $this->getJson(route('api.v1.me.gyms.index'))->assertJsonPath('data.0.features', ['classes', 'progress']);
});

it('sells nothing online without online payments, but still checks a link sent before', function () {
    ChapaAccount::factory()->for($this->gym)->create(['secret_key' => 'CHASECK_TEST-demogymkey']);
    $membership = Membership::factory()->for($this->member)->for($this->plan)->create();
    TrainingPackage::factory()->for($this->gym)->create();
    fakeChapaCheckout();
    actingAsMember($this->member);
    $link = $this->postJson(($this->my)('memberships.payment-link.store', ['membership' => $membership->id]))->assertCreated()->json('data.id');
    ($this->putOn)(Feature::Classes, Feature::Training);

    $this->getJson(($this->my)('training-packages.index'))->assertJsonPath('can_buy', false)->assertJsonCount(1, 'data');
    $this->postJson(($this->my)('plans.purchase.store', ['plan' => $this->plan->id]))->assertJsonValidationErrors(['chapa_account' => 'take online payments']);

    fakeChapaPaid(PaymentLink::query()->acrossOrganizations()->findOrFail($link));
    $this->postJson(($this->my)('payment-links.check', ['payment_link' => $link]))->assertOk()->assertJsonPath('data.status', 'paid');
});

it('doesn\'t sell training or class passes the plan lacks', function () {
    ChapaAccount::factory()->for($this->gym)->create();
    $package = TrainingPackage::factory()->for($this->gym)->create();
    $passType = ClassPassType::factory()->for($this->gym)->create();
    ($this->putOn)(Feature::OnlinePayments);
    actingAsMember($this->member);

    $this->getJson(($this->my)('training-packages.index'))->assertOk()->assertExactJson(['can_buy' => false, 'data' => []]);
    $this->getJson(($this->my)('class-pass-types.index'))->assertOk()->assertExactJson(['can_buy' => false, 'data' => []]);
    $refusal = ['message' => 'This gym doesn\'t offer this in the app. Please ask at the gym.', 'code' => 'NOT_IN_PACKAGE'];
    $this->postJson(($this->my)('training-packages.purchase.store', ['training_package' => $package->id]))->assertForbidden()->assertExactJson($refusal);
    $this->postJson(($this->my)('class-pass-types.purchase.store', ['class_pass_type' => $passType->id]))->assertForbidden()->assertExactJson($refusal);
});

it('shows a member\'s progress from before, with nothing new to record', function () {
    Measurement::factory()->for($this->member)->create();
    actingAsMember($this->member);
    $this->getJson(($this->my)('progress.show'))->assertJsonPath('data.can_record', true);
    ($this->putOn)();

    $this->getJson(($this->my)('progress.show'))->assertOk()->assertJsonPath('data.can_record', false);
    $this->getJson(($this->my)('measurements.index'))->assertOk()->assertJsonCount(1, 'data');
    $this->postJson(($this->my)('measurements.store'), ['taken_on' => '2026-12-01', 'weight' => 80])->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');
    $this->postJson(($this->my)('goals.store'), ['measure' => 'weight', 'target' => 70])->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');
});

it('offers refer a friend only with offers, and its link only with the sign-up page', function (array $features, bool $isOn, bool $hasALink) {
    ($this->inTheGym)(fn () => ReferralTerms::of($this->gym)->set('300', '10%'));
    ($this->putOn)(...$features);
    actingAsMember($this->member);

    $answer = $this->getJson(($this->my)('referrals.show'))->assertOk()->assertJsonPath('data.on', $isOn)->assertJsonPath('data.code', $this->member->referral_code)->json('data');

    expect($answer['link'] !== null)->toBe($hasALink)
        ->and($answer['you_get'] !== null)->toBe($isOn)
        ->and($answer['friend_gets'] !== null)->toBe($isOn);
})->with([
    'both' => [[Feature::Offers, Feature::Leads], true, true],
    'only offers' => [[Feature::Offers], true, false],
    'only leads' => [[Feature::Leads], false, true],
    'neither' => [[], false, false],
]);

it('sends people to the gym instead of the sign-up page without leads', function () {
    $answers = ['full_name' => 'Dawit Alemu', 'phone' => '0922 11 22 33', 'agree' => '1'];
    $this->get(route('join', 'demo-gym'))->assertOk();
    ($this->putOn)();

    $this->get(route('join', 'demo-gym'))->assertForbidden()->assertSee('To join Demo Gym, visit or call the gym.')->assertDontSee('Phone number');
    $this->get(route('join', ['gym' => 'demo-gym', 'lang' => 'am']))->assertSee('ወደ ጂሙ ይሂዱ');
    $this->post(route('join.store', 'demo-gym'), $answers)->assertForbidden();

    expect(Lead::query()->acrossOrganizations()->exists())->toBeFalse();
});

it('opens every other page of the app at a gym with the basics only', function () {
    ($this->putOn)();
    actingAsMember($this->member);

    foreach (['dashboard', 'classes.index', 'class-bookings.index', 'class-passes.index', 'training.index', 'invoices.index', 'promo-codes.index', 'plans.index', 'payments.index', 'my-data'] as $page) {
        $this->getJson(($this->my)($page))->assertOk();
    }
});
