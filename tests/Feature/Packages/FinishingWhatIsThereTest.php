<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * A gym that had everything and is now on the smallest plan (ADR 0081):
 * what it has can be used up, paid and ended, and nothing new started.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->owner = actingAsStaff($this->gym, StaffRole::Owner);
    $this->url = '/api/v1/organizations/demo-gym';
    $this->moveDown = fn () => GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including([])->create()));
});

it('books, cancels and refunds a class pass sold before', function () {
    $yoga = ClassType::factory()->for($this->gym)->create();
    $type = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 10]);
    $pass = ClassPass::sell($this->member, $type, $this->main, $this->owner);
    $class = GroupClass::factory()->for($this->gym)->create(['class_type_id' => $yoga->id, 'branch_id' => $this->main->id, 'starts_at' => now()->addDay()]);
    ($this->moveDown)();

    $this->postJson("{$this->url}/group-classes/{$class->id}/bookings", ['member_id' => $this->member->id])->assertCreated();
    expect($pass->refresh()->classesLeftToBook())->toBe(9);

    $this->postJson("{$this->url}/class-passes", ['member_id' => $this->member->id, 'class_pass_type_id' => $type->id, 'branch_id' => $this->main->id])
        ->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');
    $this->postJson("{$this->url}/class-passes/{$pass->id}/cancel", ['reason' => 'Moved away'])->assertOk();
});

it('books training sold before, and takes what is owed on it', function () {
    $pack = TrainingPack::factory()->for($this->member)->create(['branch_id' => $this->main->id]);
    ($this->moveDown)();
    app(CurrentStaff::class)->set($this->owner);

    expect(Gate::allows('book', $pack))->toBeTrue()
        ->and(Gate::allows('create', TrainingPack::class))->toBeFalse();
    $this->postJson("{$this->url}/training-packs/{$pack->id}/payments", ['amount' => '100', 'method' => 'cash', 'branch_id' => $this->main->id])->assertCreated();
    $this->postJson("{$this->url}/training-packs/{$pack->id}/cancel", ['reason' => 'Moved away'])->assertOk();
});

it('takes and cancels open invoices, voids a shop sale and counts the stock left, but sells nothing more', function () {
    $raise = fn (): Invoice => Invoice::raise($this->owner, $this->member, $this->main, [['description' => 'Locker', 'quantity' => 1, 'unit_price' => Money::of('300')]]);
    [$paid, $cancelled] = [$raise(), $raise()];
    $water = Product::factory()->for($this->gym)->create(['price' => Money::of('25')]);
    StockMovement::receive($this->owner, $this->main, [['product' => $water, 'quantity' => 10]]);
    $sale = ShopSale::sell($this->owner, $this->main, $this->member, [['product' => $water, 'quantity' => 2]], PaymentMethod::Cash);
    ($this->moveDown)();

    $this->postJson("{$this->url}/invoices/{$paid->id}/payments", ['amount' => '300', 'method' => 'cash', 'branch_id' => $this->main->id])->assertCreated();
    $this->postJson("{$this->url}/invoices/{$cancelled->id}/cancel", ['reason' => 'Raised by mistake'])->assertOk();
    $this->postJson("{$this->url}/shop-sales/{$sale->id}/void", ['reason' => 'Wrong product'])->assertOk();
    $this->postJson("{$this->url}/stock/counts", ['branch_id' => $this->main->id, 'product_id' => $water->id, 'counted' => 9])->assertCreated();

    expect(StockMovement::levelOf($water, $this->main))->toBe(9)
        ->and(fn () => ShopSale::sellOnInvoice($this->owner, $this->main, $this->member, [['product' => $water, 'quantity' => 1]]))->toThrow(NotInPackage::class);
});

it('still takes a promo code given before, and gives a reward already earned, but records no new friend', function () {
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,000')]);
    PromoCode::factory()->for($this->gym)->create(['code' => 'WELCOME10', 'discount' => '10%']);
    ReferralTerms::of($this->gym)->set('10%', null);
    $friend = Member::factory()->for($this->main, 'homeBranch')->create();
    Referrals::recordFor($friend, $this->member);
    ($this->moveDown)();

    $membership = $this->postJson("{$this->url}/members/{$friend->id}/memberships", ['plan_id' => $plan->id, 'branch_id' => $this->main->id, 'promo_code' => 'WELCOME10'])
        ->assertCreated()
        ->assertJsonPath('data.price.amount_minor', 90000)
        ->json('data.id');
    Payment::receive(Membership::query()->findOrFail($membership), Money::of('900'), PaymentMethod::Cash, null, $this->main, $this->gym->today(), $this->owner);

    expect(Referrals::rewardsOf($this->member)->count())->toBe(1)
        ->and(ReferralTerms::of($this->gym)->areOn())->toBeFalse()
        ->and(Referrals::refusalToSend('+251922112233', $this->member)?->getMessage())->toBe('The gym\'s platform plan doesn\'t include refer a friend.');
});

it('follows up leads it has, without adding any', function () {
    $lead = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, $this->main, $this->owner);
    ($this->moveDown)();

    $this->postJson("{$this->url}/leads/{$lead->id}/notes", ['kind' => 'call', 'body' => 'Called, comes on Monday'])->assertSuccessful();
    $this->getJson("{$this->url}/leads")->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("{$this->url}/leads", ['name' => 'Sara Bekele', 'phone' => '0922112244'])->assertForbidden();
});

it('pays the months staff pay was in the plan, and none after', function () {
    PayTerms::setFor($this->owner, PayBasis::Monthly, Money::of('8,000'), CarbonImmutable::parse('2026-11-01'), false, false, $this->owner);
    ($this->moveDown)();
    $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00', 'Africa/Addis_Ababa'));
    $approve = fn (string $month): MonthPay => MonthPay::approve($this->owner, CarbonImmutable::parse($month), app(PaySheets::class)->for($this->owner->refresh(), CarbonImmutable::parse($month), CarbonImmutable::now())->net(), true, $this->owner);

    expect($approve('2026-12-01')->approved_at)->not->toBeNull()
        ->and(fn () => $approve('2027-01-01'))->toThrow(PayRefused::class, 'no longer includes staff pay')
        ->and(fn () => PayTerms::setFor($this->owner, PayBasis::Monthly, Money::of('9,000'), CarbonImmutable::parse('2027-03-01'), false, false, $this->owner))->toThrow(PayRefused::class)
        ->and(fn () => SalaryAdvance::give($this->owner, Money::of('500'), 1, PaidHow::of($this->gym, CarbonImmutable::parse('2027-02-02'), PaymentMethod::Cash), $this->owner))->toThrow(PayRefused::class);
});

it('shows a member\'s measurements on their page, with nothing new to record', function () {
    Measurement::factory()->for($this->member)->create();
    ($this->moveDown)();
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ViewMember::class, ['record' => $this->member->id])
        ->assertOk()
        ->assertSee('Progress')
        ->assertActionHidden('recordMeasurements')
        ->assertActionHidden('setGoal');
});
