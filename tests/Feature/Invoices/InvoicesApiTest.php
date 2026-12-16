<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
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
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->locker = Charge::factory()->for($this->gym)->create(['name' => 'Locker for a month', 'price' => Money::of('300')]);
    $this->route = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('raises an invoice from the price list and typed lines, takes a payment on it and lists it', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $id = $this->postJson(($this->route)('invoices.store'), [
        'member_id' => $this->member->id,
        'branch_id' => $this->main->id,
        'lines' => [
            ['charge_id' => $this->locker->id, 'quantity' => 2],
            ['description' => 'Lost key', 'unit_price' => '150'],
        ],
        'due_on' => '2026-12-31',
    ])
        ->assertCreated()
        ->assertJsonPath('data.number', 'INV-1')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.lines.0.description', 'Locker for a month')
        ->assertJsonPath('data.lines.0.amount.amount_minor', 60000)
        ->assertJsonPath('data.total.amount_minor', 75000)
        ->json('data.id');

    $this->postJson(($this->route)('invoices.payments.store', ['invoice' => $id]), ['amount' => '500', 'method' => 'cash', 'branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.invoice.number', 'INV-1');

    $this->getJson(($this->route)('invoices.index', ['status' => 'part_paid']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.balance_due.amount_minor', 25000);

    $this->getJson(($this->route)('invoices.show', ['invoice' => $id]))->assertOk()->assertJsonPath('data.status', 'part_paid');
});

it('refuses lines without a price, branches the staff member doesn\'t work at, and too much money', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson(($this->route)('invoices.store'), ['member_id' => $this->member->id, 'branch_id' => $this->bole->id, 'lines' => [['description' => 'Towel']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id', 'lines.0.unit_price']);

    $invoice = Invoice::raise(actingAsStaff($this->gym, StaffRole::Owner), $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson(($this->route)('invoices.payments.store', ['invoice' => $invoice->id]), ['amount' => '60', 'method' => 'cash', 'branch_id' => $this->main->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
});

it('lets managers cancel an unpaid invoice with a reason, but not receptionists, and not once paid', function () {
    $owner = actingAsStaff($this->gym, StaffRole::Owner);
    $unpaid = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    $paid = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    Payment::receive($paid, Money::of('50'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $owner);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->postJson(($this->route)('invoices.cancel', ['invoice' => $unpaid->id]), ['reason' => 'Twice'])->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $this->postJson(($this->route)('invoices.cancel', ['invoice' => $unpaid->id]), ['reason' => 'Raised twice'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled.reason', 'Raised twice');
    $this->postJson(($this->route)('invoices.cancel', ['invoice' => $paid->id]), ['reason' => 'Raised twice'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('invoice');
});

it('opens a Chapa link for what is owed, and hides other branches\' invoices', function () {
    ChapaAccount::factory()->for($this->gym)->create();
    $owner = actingAsStaff($this->gym, StaffRole::Owner);
    $atMain = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    $atBole = Invoice::raise($owner, $this->member, $this->bole, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    fakeChapaCheckout();

    actingAsStaff($this->gym, StaffRole::Accountant, $this->main);
    $this->postJson(($this->route)('invoices.payment-link.store', ['invoice' => $atMain->id]), ['branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.invoice.number', 'INV-1');
    $this->getJson(($this->route)('invoices.index'))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(($this->route)('invoices.show', ['invoice' => $atBole->id]))->assertForbidden();
    $this->postJson(($this->route)('invoices.store'), ['member_id' => $this->member->id, 'branch_id' => $this->main->id, 'lines' => [['charge_id' => $this->locker->id]]])->assertForbidden();
});
