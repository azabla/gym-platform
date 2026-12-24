<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    // Noon in Addis Ababa, with 12 of Monthly's 30 days left.
    $this->travelTo('2026-03-19 09:00:00');
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->piassa = Branch::factory()->for($this->gym)->create(['name' => 'Piassa']);
    $this->hana = Member::factory()->for($this->bole, 'homeBranch')->create();
    $this->seller = Staff::factory()->for($this->gym)->owner()->create();
    $plan = fn (string $name, string $price, int $days): Plan => Plan::factory()->for($this->gym)->create(['name' => $name, 'price' => Money::of($price), 'duration_count' => $days, 'duration_unit' => DurationUnit::Day]);
    $this->monthlyPlan = $plan('Monthly', '2,500', 30);
    $this->threeMonths = $plan('3 Months', '6,500', 90);
    $this->dayPass = $plan('Day pass', '300', 1);
    $this->monthly = Membership::sell($this->hana, $this->monthlyPlan, CarbonImmutable::parse('2026-03-01'), $this->seller);
    Payment::receive($this->monthly, Money::of('2,500'), PaymentMethod::Telebirr, 'CJ12ABC34D', $this->bole, $this->gym->today(), $this->seller);
    $this->url = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', 'membership' => $this->monthly->id, ...$parameters]);
    $this->quote = fn (Plan $plan, array $with = []): TestResponse => $this->getJson(($this->url)('memberships.plan-change.show', ['plan_id' => $plan->id, ...$with]));
    $this->change = fn (Plan $plan, array $with = []): TestResponse => $this->postJson(($this->url)('memberships.plan-change.store'), ['plan_id' => $plan->id, ...$with]);
});

it('says what the change comes to, without making it', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->bole);
    $yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $yoga->includeOnlyIn($this->monthlyPlan);
    $class = GroupClass::factory()->for($yoga, 'classType')->create(['branch_id' => $this->bole->id, 'starts_at' => CarbonImmutable::parse('2026-03-21 18:00', 'Africa/Addis_Ababa')->utc()]);
    $class->book($this->hana, null, CarbonImmutable::now());

    ($this->quote)($this->threeMonths)
        ->assertOk()
        ->assertJsonPath('data.membership_id', $this->monthly->id)
        ->assertJsonPath('data.plan', ['id' => $this->threeMonths->id, 'name' => '3 Months'])
        ->assertJsonPath('data.starts_on', '2026-03-19')
        ->assertJsonPath('data.ends_on', '2026-06-16')
        ->assertJsonPath('data.price.amount_minor', 650000)
        ->assertJsonPath('data.unused.days', 30)
        ->assertJsonPath('data.unused.days_left', 12)
        ->assertJsonPath('data.unused.visits', null)
        ->assertJsonPath('data.unused.value.amount_minor', 100000)
        ->assertJsonPath('data.credit.amount_minor', 100000)
        ->assertJsonPath('data.to_pay.amount_minor', 550000)
        ->assertJsonPath('data.left_to_refund.amount_minor', 0)
        ->assertJsonPath('data.still_owed.amount_minor', 0)
        ->assertJsonPath('data.can_make', true)
        ->assertJsonPath('data.memberships_moved', 0)
        ->assertJsonPath('data.places_cancelled', [[
            'class_id' => $class->id,
            'class_type' => ['id' => $yoga->id, 'name' => 'Yoga'],
            'branch' => ['id' => $this->bole->id, 'name' => 'Bole'],
            'starts_at' => '2026-03-21T18:00:00+03:00',
        ]]);

    expect($this->monthly->refresh()->changed_to_id)->toBeNull();
});

it('changes the plan and takes the payment sent with it at the only branch they work at', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->bole);

    $new = ($this->change)($this->threeMonths, ['payment' => ['amount' => '2,000', 'method' => 'telebirr', 'reference' => 'ab 12 cd']])
        ->assertCreated()
        ->assertJsonPath('data.plan.name', '3 Months')
        ->assertJsonPath('data.starts_on', '2026-03-19')
        ->assertJsonPath('data.amount_paid.amount_minor', 300000)
        ->assertJsonPath('data.balance_due.amount_minor', 350000)
        ->assertJsonPath('data.changed_to', null)
        ->assertJsonPath('data.changed_from', ['id' => $this->monthly->id, 'plan' => ['id' => $this->monthlyPlan->id, 'name' => 'Monthly'], 'starts_on' => '2026-03-01', 'ends_on' => '2026-03-18'])
        ->json('data.id');

    $this->getJson(($this->url)('memberships.show'))
        ->assertOk()
        ->assertJsonPath('data.status', 'expired')
        ->assertJsonPath('data.changed_to.id', $new)
        ->assertJsonPath('data.changed_from', null)
        ->assertJsonPath('data.unused_value.amount_minor', 100000)
        ->assertJsonPath('data.left_to_refund.amount_minor', 0)
        ->assertJsonPath('data.balance_due.amount_minor', 0);

    $payment = Payment::query()->where('membership_id', $new)->where('method', PaymentMethod::Telebirr)->sole();
    expect($payment->reference)->toBe('AB12CD')->and($payment->branch_id)->toBe($this->bole->id);
});

it('leaves a change with money to give back to a manager, who refunds it on the old one', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->bole);
    ($this->quote)($this->dayPass)->assertOk()->assertJsonPath('data.can_make', false)->assertJsonPath('data.left_to_refund.amount_minor', 70000);
    ($this->change)($this->dayPass)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['plan_id' => 'This change leaves 700.00 ETB to give back, so an owner or manager has to make it.']);
    expect($this->monthly->refresh()->changed_to_id)->toBeNull();

    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    ($this->change)($this->dayPass)->assertCreated()->assertJsonPath('data.balance_due.amount_minor', 0);
    $refund = fn (string $amount): TestResponse => $this->postJson(($this->url)('memberships.refunds.store'), ['amount' => $amount, 'method' => 'cash']);

    $refund('701')->assertUnprocessable()->assertJsonValidationErrors(['amount' => 'Only 700.00 ETB is left to refund on this membership.']);
    $refund('700')->assertCreated();
    $this->getJson(($this->url)('memberships.show'))->assertJsonPath('data.left_to_refund.amount_minor', 0);
});

it('prices the new plan by a promo code, or by a discount only owners and managers type', function () {
    PromoCode::factory()->for($this->gym)->create(['code' => 'NEW10', 'discount' => '10%']);
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->bole);

    ($this->quote)($this->threeMonths, ['promo_code' => 'new10'])
        ->assertOk()
        ->assertJsonPath('data.list_price.amount_minor', 650000)
        ->assertJsonPath('data.price.amount_minor', 585000)
        ->assertJsonPath('data.to_pay.amount_minor', 485000);
    ($this->quote)($this->threeMonths, ['promo_code' => 'NOPE'])->assertUnprocessable()->assertJsonValidationErrors('promo_code');
    ($this->change)($this->threeMonths, ['discount' => '500', 'discount_reason' => 'Long-time member'])->assertUnprocessable()->assertJsonValidationErrors('discount');

    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    ($this->change)($this->threeMonths, ['discount' => '500', 'discount_reason' => 'Long-time member'])
        ->assertCreated()
        ->assertJsonPath('data.price.amount_minor', 600000)
        ->assertJsonPath('data.discount.reason', 'Long-time member')
        ->assertJsonPath('data.balance_due.amount_minor', 500000);
});

it('refuses a payment that can\'t be taken, and changes nothing', function (array $payment, string $field, ?string $message = null) {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->bole);

    ($this->change)($this->threeMonths, ['payment' => ['amount' => '1,000', 'method' => 'cash', ...$payment]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($message === null ? $field : [$field => $message]);

    expect($this->monthly->refresh()->changed_to_id)->toBeNull()
        ->and(Payment::query()->count())->toBe(1);
})->with([
    'more than is left to pay' => [['amount' => '5,501'], 'payment.amount', 'Only 5,500.00 ETB is still due on this membership.'],
    'nothing' => [['amount' => '0'], 'payment.amount'],
    'no transaction number' => [['method' => 'telebirr'], 'payment.reference'],
    'one already recorded' => [['method' => 'telebirr', 'reference' => 'cj12abc34d'], 'payment.reference'],
    'a method not for the desk' => [['method' => 'plan_change'], 'payment.method'],
    'no amount' => [['amount' => null], 'payment.amount'],
]);

it('takes a payment only at a branch they work at', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->bole);

    ($this->change)($this->threeMonths, ['payment' => ['amount' => '1,000', 'method' => 'cash', 'branch_id' => $this->piassa->id]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('payment.branch_id');
});

it('refuses the same plan, one that has ended and an archived member', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);

    ($this->quote)($this->monthlyPlan)->assertUnprocessable()->assertJsonValidationErrors('plan_id');
    $this->hana->delete();
    ($this->change)($this->threeMonths)->assertUnprocessable()->assertJsonValidationErrors(['membership' => 'This member is archived.']);
    $this->hana->restore();
    $this->travelTo('2026-04-02 09:00:00');
    ($this->change)($this->threeMonths)->assertUnprocessable()->assertJsonValidationErrors(['membership' => 'This membership has already ended.']);
});

it('is for those who sell, at their own gym', function () {
    foreach ([StaffRole::Trainer, StaffRole::Accountant] as $role) {
        actingAsStaff($this->gym, $role, $this->bole);
        ($this->quote)($this->threeMonths)->assertForbidden();
        ($this->change)($this->threeMonths)->assertForbidden();
    }

    $elsewhere = Organization::factory()->create(['slug' => 'another-gym']);
    app(CurrentOrganization::class)->run($elsewhere, fn (): Staff => actingAsStaff($elsewhere, StaffRole::Owner));
    $this->postJson(route('api.v1.organizations.memberships.plan-change.store', ['organization' => 'another-gym', 'membership' => $this->monthly->id]), ['plan_id' => $this->threeMonths->id])->assertNotFound();
});

it('shows the member both memberships, and the moved money on the receipt', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    $new = ($this->change)($this->dayPass)->assertCreated()->json('data.id');
    actingAsMember($this->hana);

    $this->getJson(route('api.v1.me.gyms.memberships.index', ['organization' => 'demo-gym']))
        ->assertOk()
        ->assertJsonPath('data.0.id', $new)
        ->assertJsonPath('data.0.changed_from.plan.name', 'Monthly')
        ->assertJsonPath('data.0.unused_value', null)
        ->assertJsonPath('data.1.changed_to.id', $new)
        ->assertJsonPath('data.1.unused_value.amount_minor', 100000)
        ->assertJsonPath('data.1.left_to_refund.amount_minor', 70000);

    expect($this->getJson(route('api.v1.me.gyms.payments.index', ['organization' => 'demo-gym']))->assertOk()->json('data.*.method'))->toContain('plan_change');
});

it('lists memberships with one look for all their changes', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    ($this->change)($this->threeMonths)->assertCreated();
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(($this->url)('members.memberships.index', ['member' => $this->hana->id]))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $withTwo = $queries();

    $this->travelTo('2026-03-25 09:00:00');
    $this->monthly = Membership::query()->latest('id')->firstOrFail();
    ($this->change)($this->monthlyPlan)->assertCreated();

    expect($queries())->toBeLessThanOrEqual($withTwo);
});
