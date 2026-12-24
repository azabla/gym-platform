<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    fakeChapaCheckout('https://checkout.chapa.co/checkout/payment/hana');
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create();
    ChapaAccount::factory()->for($this->gym)->create();
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('1000')]);
    $this->monthly = Membership::factory()->create(['member_id' => $this->hana->id, 'plan_id' => $plan->id]);
    $this->agreed = fn (Membership|TrainingPack|ClassPass $sale, array $parts): PaymentAgreement => PaymentAgreement::factory()->about($sale)
        ->withParts($parts)
        ->create(['agreed_on' => '2026-12-10', 'agreed_by_staff_id' => $this->owner->id, 'note' => 'Pays after payday']);
    $this->myRoute = fn (string $name, array $parameters = []): string => route("api.v1.me.gyms.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->pay = fn (array $data = []) => $this->postJson(($this->myRoute)('memberships.payment-link.store', ['membership' => $this->monthly->id]), $data);
});

it('shows me the parts I agreed to pay and what is due now, without the staff\'s note', function () {
    ($this->agreed)($this->monthly, ['2026-12-10' => '400', '2026-12-31' => '600']);
    Payment::receive($this->monthly, Money::of('150'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-10'), $this->owner);
    actingAsMember($this->hana);

    $answer = $this->getJson(($this->myRoute)('memberships.show', ['membership' => $this->monthly->id]))
        ->assertOk()
        ->assertJsonPath('data.due_now.amount_minor', 25000)
        ->assertJsonPath('data.parts.*.due_on', ['2026-12-10', '2026-12-31'])
        ->assertJsonPath('data.parts.*.amount.amount_minor', [40000, 60000])
        ->assertJsonPath('data.parts.*.owed.amount_minor', [25000, 60000])
        ->assertJsonPath('data.parts.*.status', ['due_today', 'upcoming'])
        ->assertJsonMissingPath('data.agreement');

    expect($answer->getContent())->not->toContain('payday');
});

it('shows no parts and everything owed when none are agreed', function () {
    actingAsMember($this->hana);

    $this->getJson(($this->myRoute)('memberships.index'))
        ->assertOk()
        ->assertJsonPath('data.0.parts', [])
        ->assertJsonPath('data.0.due_now.amount_minor', 100000);
    $this->getJson(($this->myRoute)('dashboard'))->assertOk()->assertJsonPath('data.next_part', null);
});

it('shows the first part to pay on the home screen, over everything I pay in parts', function () {
    ($this->agreed)($this->monthly, ['2026-12-20' => '400', '2026-12-31' => '600']);
    $pack = TrainingPack::factory()->create(['member_id' => $this->hana->id, 'branch_id' => $this->main->id, 'price' => Money::of('900')]);
    ($this->agreed)($pack, ['2026-12-12' => '500', '2026-12-28' => '400']);
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Africa/Addis_Ababa'));
    actingAsMember($this->hana);

    $this->getJson(($this->myRoute)('dashboard'))
        ->assertOk()
        ->assertJsonPath('data.next_part.training_pack_id', $pack->id)
        ->assertJsonPath('data.next_part.membership_id', null)
        ->assertJsonPath('data.next_part.for', $pack->package->name)
        ->assertJsonPath('data.next_part.due_on', '2026-12-12')
        ->assertJsonPath('data.next_part.status', 'late')
        ->assertJsonPath('data.next_part.owed.amount_minor', 50000)
        ->assertJsonPath('data.next_part.due_now.amount_minor', 50000);
});

it('lets me pay what is due now or all of it, and change my mind before paying', function () {
    ($this->agreed)($this->monthly, ['2026-12-10' => '400', '2026-12-31' => '600']);
    actingAsMember($this->hana);

    $next = ($this->pay)(['pay' => 'due_now'])->assertCreated()->assertJsonPath('data.amount.amount_minor', 40000)->json('data.id');
    ($this->pay)(['pay' => 'due_now'])->assertOk()->assertJsonPath('data.id', $next);
    // An app that doesn't ask gets the open link as it is, as before.
    ($this->pay)()->assertOk()->assertJsonPath('data.id', $next);

    $all = ($this->pay)(['pay' => 'all'])->assertCreated()->assertJsonPath('data.amount.amount_minor', 100000)->json('data.id');
    actingAsOrganization($this->gym);
    expect(PaymentLink::query()->findOrFail($next)->status)->toBe(PaymentLinkStatus::Cancelled)
        ->and(PaymentLink::query()->pending()->sole()->id)->toBe($all);
});

it('pays everything when I don\'t choose, as before', function () {
    ($this->agreed)($this->monthly, ['2026-12-10' => '400', '2026-12-31' => '600']);
    actingAsMember($this->hana);

    ($this->pay)()->assertCreated()->assertJsonPath('data.amount.amount_minor', 100000);
});

it('keeps a link staff made, whatever I choose', function () {
    ($this->agreed)($this->monthly, ['2026-12-10' => '400', '2026-12-31' => '600']);
    $staffs = PaymentLink::factory()->create(['membership_id' => $this->monthly->id, 'member_id' => $this->hana->id, 'branch_id' => $this->main->id, 'amount' => Money::of('700'), 'created_by_staff_id' => $this->owner->id]);
    actingAsMember($this->hana);

    ($this->pay)(['pay' => 'due_now'])->assertOk()->assertJsonPath('data.id', $staffs->id)->assertJsonPath('data.amount.amount_minor', 70000);
});

it('refuses a choice it doesn\'t know, and paying when nothing is owed', function () {
    actingAsMember($this->hana);
    ($this->pay)(['pay' => 'half'])->assertUnprocessable()->assertJsonValidationErrors(['pay']);

    actingAsOrganization($this->gym);
    Payment::receive($this->monthly, Money::of('1000'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-10'), $this->owner);
    actingAsMember($this->hana);
    ($this->pay)(['pay' => 'due_now'])->assertUnprocessable()->assertJsonValidationErrors(['membership']);
});

it('shows and takes parts of training and class passes too', function (string $list, string $payRoute, Closure $sell) {
    $sale = $sell->call($this);
    ($this->agreed)($sale, ['2026-12-10' => '300', '2026-12-31' => '700']);
    actingAsMember($this->hana);

    $this->getJson(($this->myRoute)($list))
        ->assertOk()
        ->assertJsonPath('data.0.due_now.amount_minor', 30000)
        ->assertJsonPath('data.0.parts.*.status', ['due_today', 'upcoming']);
    $url = ($this->myRoute)($payRoute, [str_starts_with($payRoute, 'training') ? 'training_pack' : 'class_pass' => $sale->id]);
    $this->postJson($url, ['pay' => 'due_now'])->assertCreated()->assertJsonPath('data.amount.amount_minor', 30000);
    $this->postJson($url, ['pay' => 'all'])->assertCreated()->assertJsonPath('data.amount.amount_minor', 100000);
})->with([
    'training' => ['training.index', 'training.payment-link.store', fn (): TrainingPack => TrainingPack::factory()->create(['member_id' => $this->hana->id, 'branch_id' => $this->main->id, 'price' => Money::of('1000')])],
    'a class pass' => ['class-passes.index', 'class-passes.payment-link.store', fn (): ClassPass => ClassPass::factory()->create(['member_id' => $this->hana->id, 'branch_id' => $this->main->id, 'price' => Money::of('1000')])],
]);
