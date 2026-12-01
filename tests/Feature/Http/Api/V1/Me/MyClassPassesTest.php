<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\MemberDiscount;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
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
    $this->tigist = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['name' => '10 classes', 'price' => Money::of('1,500'), 'classes_count' => 10, 'valid_days' => 60]);
    ChapaAccount::factory()->for($this->gym)->create(['secret_key' => 'CHASECK_TEST-demogymkey']);
    $this->url = fn (string $route, array $parameters = []): string => route("api.v1.me.gyms.{$route}", ['organization' => 'demo-gym', ...$parameters]);
});

it('lists the passes on sale with what they cover and where', function () {
    $dropIn = ClassPassType::factory()->for($this->gym)->dropIn()->create(['name' => 'Yoga drop-in']);
    $dropIn->coverOnly($this->yoga);
    $dropIn->makeAvailableOnlyAt($this->bole);
    actingAsMember($this->tigist);

    $this->getJson(($this->url)('class-pass-types.index'))
        ->assertOk()
        ->assertJsonPath('can_buy', true)
        ->assertJsonPath('data.0.name', 'Yoga drop-in')
        ->assertJsonPath('data.0.covers_every_class', false)
        ->assertJsonPath('data.0.class_types', [['id' => $this->yoga->id, 'name' => 'Yoga']])
        ->assertJsonPath('data.0.branches', [['id' => $this->bole->id, 'name' => 'Bole']])
        ->assertJsonPath('data.1.price_per_class.amount_minor', 15000)
        ->assertJsonPath('data.1.branches.1.name', 'Main');
});

it('buys a pass with a Chapa link, creating it once paid, then books with it', function () {
    actingAsMember($this->tigist);
    fakeChapaCheckout();

    $id = $this->postJson(($this->url)('class-pass-types.purchase.store', ['class_pass_type' => $this->passType->id]), ['branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.class_pass_type.name', '10 classes')
        ->assertJsonPath('data.amount.amount_minor', 150000)
        ->json('data.id');

    $this->postJson(($this->url)('class-pass-types.purchase.store', ['class_pass_type' => $this->passType->id]), ['branch_id' => $this->main->id])
        ->assertOk()
        ->assertJsonPath('data.id', $id);

    fakeChapaPaid(PaymentLink::query()->acrossOrganizations()->findOrFail($id));

    $pass = null;
    $this->postJson(($this->url)('payment-links.check', ['payment_link' => $id]))
        ->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.class_pass_id', ($pass = ClassPass::query()->acrossOrganizations()->sole())->id);

    expect($pass->sold_in_app)->toBeTrue()
        ->and($pass->sold_by_staff_id)->toBeNull()
        ->and($pass->starts_on->toDateString())->toBe('2026-12-01');

    $groupClass = GroupClass::factory()->for($this->yoga, 'classType')->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse('2026-12-02 07:00', 'Africa/Addis_Ababa')->utc()]);

    $this->getJson(($this->url)('classes.index'))
        ->assertJsonPath('data.0.can_book', true)
        ->assertJsonPath('data.0.books_with', ['kind' => 'class_pass', 'class_pass' => ['id' => $pass->id, 'name' => '10 classes']]);

    $this->postJson(($this->url)('classes.book', ['group_class' => $groupClass->id]))->assertSuccessful();

    $this->getJson(($this->url)('class-passes.index'))
        ->assertJsonPath('data.0.name', '10 classes')
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.0.classes_left', 10)
        ->assertJsonPath('data.0.classes_booked', 1)
        ->assertJsonPath('data.0.balance_due.amount_minor', 0);

    $this->getJson(($this->url)('class-bookings.index'))
        ->assertJsonPath('data.0.booked_with.kind', 'class_pass');
});

it('refuses a branch where the pass isn\'t sold and a gym without Chapa', function () {
    $this->passType->makeAvailableOnlyAt($this->main);
    actingAsMember($this->tigist);
    $url = ($this->url)('class-pass-types.purchase.store', ['class_pass_type' => $this->passType->id]);

    $this->postJson($url, ['branch_id' => $this->bole->id])->assertJsonValidationErrors(['branch_id']);

    ChapaAccount::query()->acrossOrganizations()->delete();
    $this->postJson($url, ['branch_id' => $this->main->id])->assertJsonValidationErrors(['chapa_account']);
});

it('cancels an unpaid plan purchase when the member buys a pass instead', function () {
    actingAsMember($this->tigist);
    fakeChapaCheckout();
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]);

    $planLink = $this->postJson(($this->url)('plans.purchase.store', ['plan' => $plan->id]))->assertCreated()->json('data.id');
    $this->postJson(($this->url)('class-pass-types.purchase.store', ['class_pass_type' => $this->passType->id]), ['branch_id' => $this->main->id])->assertCreated();

    expect(PaymentLink::query()->acrossOrganizations()->findOrFail($planLink)->status)->toBe(PaymentLinkStatus::Cancelled);
});

it('pays what is owed on a pass sold at the desk', function () {
    $pass = ClassPass::factory()->for($this->tigist)->ofType($this->passType)->create();
    actingAsMember($this->tigist);
    fakeChapaCheckout();

    $id = $this->postJson(($this->url)('class-passes.payment-link.store', ['class_pass' => $pass->id]))
        ->assertCreated()
        ->assertJsonPath('data.class_pass_id', $pass->id)
        ->assertJsonPath('data.amount.amount_minor', 150000)
        ->json('data.id');

    $this->postJson(($this->url)('class-passes.payment-link.store', ['class_pass' => $pass->id]))->assertOk()->assertJsonPath('data.id', $id);

    fakeChapaPaid(PaymentLink::query()->acrossOrganizations()->findOrFail($id));
    $this->postJson(($this->url)('payment-links.check', ['payment_link' => $id]))->assertJsonPath('data.status', 'paid');

    $this->postJson(($this->url)('class-passes.payment-link.store', ['class_pass' => $pass->id]))->assertJsonValidationErrors(['class_pass']);

    $other = ClassPass::factory()->ofType($this->passType)->create(['member_id' => Member::factory()->for($this->main, 'homeBranch')]);
    $this->postJson(($this->url)('class-passes.payment-link.store', ['class_pass' => $other->id]))->assertNotFound();
});

it('shows the member\'s group price on passes and charges it, recorded on the pass once paid', function () {
    $student = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Student', 'discount' => '10%', 'applies_to_class_passes' => true]);
    actingAsOrganization($this->gym);
    MemberDiscount::assign($this->tigist, $student, null, Staff::factory()->for($this->gym)->owner()->create());
    actingAsMember($this->tigist);
    fakeChapaCheckout();

    $this->getJson(($this->url)('class-pass-types.index'))
        ->assertJsonPath('data.0.your_price.amount_minor', 135000)
        ->assertJsonPath('data.0.your_discount', ['source' => 'discount_group', 'name' => 'Student'])
        ->assertJsonPath('data.0.price_with_code', null);

    $id = $this->postJson(($this->url)('class-pass-types.purchase.store', ['class_pass_type' => $this->passType->id]), ['branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.amount.amount_minor', 135000)
        ->json('data.id');

    fakeChapaPaid(PaymentLink::query()->acrossOrganizations()->findOrFail($id));
    $this->postJson(($this->url)('payment-links.check', ['payment_link' => $id]))->assertJsonPath('data.status', 'paid');

    $pass = ClassPass::query()->acrossOrganizations()->sole();

    expect($pass->price)->toEqual(Money::of('1,350'))
        ->and($pass->discount_group_id)->toBe($student->id)
        ->and($pass->discount_reason)->toBe('Discount group Student');
});
