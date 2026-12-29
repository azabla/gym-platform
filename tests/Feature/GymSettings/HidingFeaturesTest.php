<?php

declare(strict_types=1);

use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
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
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\PlanMove;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Pages\Insights;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Leads\LeadResource;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/*
 * Features a gym's owners switch off because it doesn't use them (ADR 0082):
 * nothing new starts, what is open is finished, and then they are gone until
 * switched on again.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->owner = actingAsStaff($this->gym, StaffRole::Owner);
    $this->url = '/api/v1/organizations/demo-gym';
    $this->hide = fn (Feature ...$features) => HiddenFeature::setTo($this->gym, array_values($features), $this->owner);
});

it('switches every feature off and on again, one gym only', function (Feature $feature) {
    $other = Organization::factory()->create();
    ($this->hide)($feature);
    $packages = app(Packages::class);

    expect($packages->includes($feature))->toBeFalse()
        ->and($packages->isHidden($feature))->toBeTrue()
        ->and($packages->shows($feature))->toBeFalse()
        ->and($packages->inPlan()->includes($feature))->toBeTrue()
        ->and($packages->lastDayOf($feature)?->toDateString())->toBe('2026-12-01')
        ->and($packages->includes($feature, $other))->toBeTrue()
        ->and(fn () => $packages->require($feature))->toThrow(NotInPackage::class, 'An owner can switch it on in Gym settings.');

    ($this->hide)();

    expect($packages->includes($feature))->toBeTrue()
        ->and(HiddenFeature::query()->count())->toBe(0);
})->with(Feature::cases());

it('takes a feature with nothing open out of the menu, though it was used, and refuses it with why', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    $water = Product::factory()->for($this->gym)->create(['price' => Money::of('25')]);
    StockMovement::receive($this->owner, $this->main, [['product' => $water, 'quantity' => 10]]);
    $sale = ShopSale::sell($this->owner, $this->main, $this->member, [['product' => $water, 'quantity' => 2]], PaymentMethod::Cash);
    expect(ProductResource::canViewAny())->toBeTrue();

    ($this->hide)(Feature::Shop, Feature::Insights);

    expect(ProductResource::canViewAny())->toBeFalse()
        ->and(Insights::canAccess())->toBeFalse()
        ->and(Gate::inspect('create', ShopSale::class)->message())->toBe('The gym switched this off: Desk shop. An owner can switch it on in Gym settings.')
        ->and(Gate::inspect('create', ShopSale::class)->code())->toBe('NOT_IN_PACKAGE');

    ($this->hide)();

    expect(ProductResource::canViewAny())->toBeTrue()
        ->and($sale->fresh())->not->toBeNull();
});

it('keeps an invoice to be paid until it is, and then hides invoices', function () {
    $invoice = Invoice::raise($this->owner, $this->member, $this->main, [['description' => 'Locker', 'quantity' => 1, 'unit_price' => Money::of('300')]]);
    ($this->hide)(Feature::Invoices);

    expect(app(Packages::class)->openIn(Feature::Invoices))->toBe(['1 invoice to be paid'])
        ->and(app(Packages::class)->shows(Feature::Invoices))->toBeTrue();
    $this->postJson("{$this->url}/invoices", ['member_id' => $this->member->id, 'branch_id' => $this->main->id, 'lines' => [['description' => 'Towel', 'quantity' => 1, 'unit_price' => '50']]])
        ->assertForbidden()->assertJsonPath('code', 'NOT_IN_PACKAGE');
    $this->postJson("{$this->url}/invoices/{$invoice->id}/payments", ['amount' => '300', 'method' => 'cash', 'branch_id' => $this->main->id])->assertCreated();

    app(Packages::class)->forget();
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    expect(app(Packages::class)->openIn(Feature::Invoices))->toBe([])
        ->and(InvoiceResource::canViewAny())->toBeFalse();
});

it('lets members use the class pass and training they paid for', function () {
    $yoga = ClassType::factory()->for($this->gym)->create();
    $type = ClassPassType::factory()->for($this->gym)->create(['classes_count' => 10, 'valid_days' => 30]);
    ClassPass::sell($this->member, $type, $this->main, $this->owner);
    $class = GroupClass::factory()->for($this->gym)->create(['class_type_id' => $yoga->id, 'branch_id' => $this->main->id, 'starts_at' => now()->addDay()]);
    TrainingPack::factory()->for($this->member)->create(['branch_id' => $this->main->id]);
    ($this->hide)(Feature::Classes, Feature::Training);

    expect(app(Packages::class)->openIn(Feature::Classes))->toBe(['Classes members already paid for, until 30 December 2026'])
        ->and(app(Packages::class)->openIn(Feature::Training))->toBe(['1 member\'s training with sessions left']);
    $this->postJson("{$this->url}/group-classes/{$class->id}/bookings", ['member_id' => $this->member->id])->assertCreated();
    $this->postJson("{$this->url}/class-passes", ['member_id' => $this->member->id, 'class_pass_type_id' => $type->id, 'branch_id' => $this->main->id])->assertForbidden();
});

it('counts leads to follow up and codes that can still be used as open', function () {
    $lead = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, $this->main, $this->owner);
    PromoCode::factory()->for($this->gym)->create(['ends_on' => '2026-11-30', 'starts_on' => '2026-11-01']);
    $code = PromoCode::giveTo($this->member, '10%', $this->owner, $this->gym->today());
    ($this->hide)(Feature::Leads, Feature::Offers);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    expect(app(Packages::class)->openIn(Feature::Offers))->toBe(['1 promo code that can still be used'])
        ->and(app(Packages::class)->openIn(Feature::Leads))->toBe(['1 lead to follow up'])
        ->and(LeadResource::canViewAny())->toBeTrue()
        ->and(LeadResource::canCreate())->toBeFalse()
        ->and($lead->exists && $code->exists)->toBeTrue();
});

it('lets the month\'s pay be finished until the end of the next, and none after', function () {
    PayTerms::setFor($this->owner, PayBasis::Monthly, Money::of('8,000'), CarbonImmutable::parse('2026-11-01'), false, false, $this->owner);
    ($this->hide)(Feature::StaffPay);
    $approve = fn (string $month): MonthPay => MonthPay::approve($this->owner, CarbonImmutable::parse($month), app(PaySheets::class)->for($this->owner->refresh(), CarbonImmutable::parse($month), CarbonImmutable::now())->net(), true, $this->owner);

    expect(app(Packages::class)->openIn(Feature::StaffPay))->toBe(['Pay of Dec 2026 and before, until 31 January 2027'])
        ->and($approve('2026-11-01')->approved_at)->not->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00', 'Africa/Addis_Ababa'));
    expect(fn () => $approve('2027-01-01'))->toThrow(Exception::class, 'The gym switched off staff pay.')
        ->and(app(Packages::class)->openIn(Feature::StaffPay))->toBe(['1 month\'s pay approved and not paid']);
});

it('takes shifts to come off the rota, and makes them again when switched on', function () {
    $sara = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    StaffHour::setFor($sara, [['branch_id' => $this->main->id, 'weekday' => 3, 'starts_at' => '08:00', 'ends_at' => '16:00']], $this->owner, CarbonImmutable::now());
    $toCome = fn (): int => Shift::query()->where('staff_id', $sara->id)->count();
    expect($toCome())->toBeGreaterThan(0);

    ($this->hide)(Feature::Shifts);
    expect($toCome())->toBe(0);

    ($this->hide)();
    expect($toCome())->toBeGreaterThan(0);
});

it('hides measurements from the member in the app', function () {
    Measurement::factory()->for($this->member)->create();
    ($this->hide)(Feature::Progress);
    actingAsMember($this->member);

    $gym = $this->getJson('/api/v1/me/gyms')->assertOk()->json('data.0');

    expect($gym['features'])->not->toContain('progress')->toContain('classes');
});

it('can\'t switch off what the plan lacks, and says what the plan itself gives when comparing plans', function () {
    $everything = PlatformPlan::factory()->create();
    GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including([Feature::Shop, Feature::Leads])->create()));

    expect(fn () => ($this->hide)(Feature::Classes))->toThrow(NotInPackage::class, 'platform plan');

    ($this->hide)(Feature::Shop);

    expect(PlanMove::of($this->gym, $everything)->opens)->not->toContain(Feature::Shop)->toContain(Feature::Classes)
        ->and(app(Packages::class)->isHidden(Feature::Classes))->toBeFalse();
});

it('logs what was switched off and on, and by whom', function () {
    ($this->hide)(Feature::Shop, Feature::Leads);
    ($this->hide)(Feature::Leads);
    ($this->hide)(Feature::Leads);

    $records = ActivityRecord::query()->orderBy('id')->get();

    expect($records->map(MoneyLogText::of(...))->all())->toBe([
        'Desk shop switched off for the gym', 'Leads and trials switched off for the gym', 'Desk shop switched on again for the gym',
    ])->and($records->pluck('staff_id')->unique()->all())->toBe([$this->owner->id]);
});
