<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Invoices\Pages\ViewInvoice;
use App\Notifications\PaymentLinkSent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0911 22 33 44']);
    $this->chapaAccount = ChapaAccount::factory()->for($this->gym)->create(['secret_key' => 'CHASECK_TEST-demogymkey']);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->invoice = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')]]);
});

it('creates a payment link for what is owed on the invoice, texts it, and records the payment once Chapa confirms it', function () {
    fakeChapaCheckout();
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->getRouteKey()])
        ->callAction('createPaymentLink', ['amount' => '300', 'branch_id' => $this->main->id])
        ->assertHasNoActionErrors();

    $link = PaymentLink::query()->sole();
    expect($link->invoice_id)->toBe($this->invoice->id)
        ->and($link->member_id)->toBe($this->member->id)
        ->and($link->description())->toBe('Invoice INV-1')
        ->and(PaymentLink::refusalToOpenForInvoice($this->invoice, Money::of('300')))->toEqual(PaymentRefused::invoiceLinkAlreadyOpen());

    Livewire::test(ViewInvoice::class, ['record' => $this->invoice->getRouteKey()])
        ->callAction('sendBySms')
        ->assertHasNoActionErrors();
    Notification::assertSentTo($this->member, PaymentLinkSent::class);

    fakeChapaPaid($link);
    $this->getJson(route('api.v1.chapa.callback', ['trx_ref' => $link->tx_ref, 'ref_id' => 'APfqvRZJ0bEn', 'status' => 'success']))->assertOk();

    $payment = Payment::query()->acrossOrganizations()->sole();
    expect($payment->invoice_id)->toBe($this->invoice->id)
        ->and($payment->method)->toBe(PaymentMethod::Chapa)
        ->and($link->fresh()->status)->toBe(PaymentLinkStatus::Paid)
        ->and(Payment::balanceOf($this->invoice)->balanceDue->isZero())->toBeTrue();
});

it('cancels the invoice\'s open link with it, and needs a refund if the member still pays it', function () {
    fakeChapaCheckout();
    $link = PaymentLink::openForInvoice($this->invoice, Money::of('300'), $this->main, null, $this->chapaAccount, route('api.v1.chapa.callback'));
    $this->invoice->cancel(Staff::factory()->for($this->gym)->owner()->create(), 'Raised twice');
    expect($link->fresh()->status)->toBe(PaymentLinkStatus::Cancelled);

    fakeChapaPaid($link);
    $this->getJson(route('api.v1.chapa.callback', ['trx_ref' => $link->tx_ref, 'ref_id' => 'APfqvRZJ0bEn', 'status' => 'success']))->assertOk();

    expect($link->fresh()->status)->toBe(PaymentLinkStatus::RefundNeeded)
        ->and(Payment::query()->acrossOrganizations()->count())->toBe(0);
});
