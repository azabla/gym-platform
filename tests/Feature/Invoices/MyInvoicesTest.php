<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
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
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->tigist = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922 34 56 78']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->invoice = Invoice::raise($this->owner, $this->tigist, $this->main, [
        ['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')],
        ['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')],
    ], CarbonImmutable::parse('2026-12-31'));
    $this->route = fn (string $name, array $parameters = []): string => route("api.v1.me.gyms.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('shows me my invoices with their lines and what I still owe, but not another member\'s', function () {
    Payment::receive($this->invoice, Money::of('100'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $this->owner);
    $someoneElse = Invoice::raise($this->owner, Member::factory()->for($this->main, 'homeBranch')->create(), $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    actingAsMember($this->tigist);

    $this->getJson(($this->route)('invoices.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.number', 'INV-1')
        ->assertJsonPath('data.0.status', 'part_paid')
        ->assertJsonPath('data.0.due_on', '2026-12-31')
        ->assertJsonPath('data.0.repeating', false)
        ->assertJsonPath('data.0.lines.1.description', 'Towel')
        ->assertJsonPath('data.0.balance_due.amount_minor', 25000);

    $this->getJson(($this->route)('invoices.show', ['invoice' => $this->invoice->id]))->assertOk()->assertJsonPath('data.total.amount_minor', 35000);
    $this->getJson(($this->route)('invoices.show', ['invoice' => $someoneElse->id]))->assertNotFound();
});

it('pays what I owe on an invoice through Chapa, giving the same link again', function () {
    ChapaAccount::factory()->for($this->gym)->create();
    fakeChapaCheckout();
    actingAsMember($this->tigist);

    $this->postJson(($this->route)('invoices.payment-link.store', ['invoice' => $this->invoice->id]))
        ->assertCreated()
        ->assertJsonPath('data.invoice_id', $this->invoice->id)
        ->assertJsonPath('data.amount.amount_minor', 35000);
    $this->postJson(($this->route)('invoices.payment-link.store', ['invoice' => $this->invoice->id]))->assertOk();

    expect(PaymentLink::query()->count())->toBe(1);
});

it('refuses to pay a cancelled invoice, or one when the gym takes no online payments', function () {
    actingAsMember($this->tigist);
    $this->postJson(($this->route)('invoices.payment-link.store', ['invoice' => $this->invoice->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('chapa_account');

    ChapaAccount::factory()->for($this->gym)->create();
    $this->invoice->cancel($this->owner, 'Raised twice');
    $this->postJson(($this->route)('invoices.payment-link.store', ['invoice' => $this->invoice->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('invoice');
});
