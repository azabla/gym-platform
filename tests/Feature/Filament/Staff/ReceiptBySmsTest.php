<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Staff\Resources\Payments\Pages\ViewPayment;
use App\Notifications\PaymentReceiptBySms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->desk = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->branch);
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create(['phone' => '0911 22 33 44']);
    $this->membership = Membership::sell($this->member, Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('3,000')]), CarbonImmutable::parse('2026-11-01'), $this->desk);
});

it('texts the receipt with what is still owed when the desk ticks it while taking a payment', function () {
    Livewire::test(ViewMembership::class, ['record' => $this->membership->getRouteKey()])
        ->callAction('takePayment', ['amount' => '1,000', 'method' => 'cash', 'branch_id' => $this->branch->id, 'paid_on' => '2026-11-29', 'text_receipt' => true])
        ->assertHasNoActionErrors();

    $payment = Payment::query()->sole();

    Notification::assertSentTo($this->member, PaymentReceiptBySms::class, function (PaymentReceiptBySms $message): bool {
        return $message->via($this->member) === [SmsChannel::class]
            && str_contains($message->toSms($this->member), 'Still owed: 2,000.00 ETB');
    });
    expect($payment->receipt_texted_at)->not->toBeNull();
});

it('texts the receipt from the payment page, at most once a minute', function () {
    $payment = Payment::receive($this->membership, Money::of('3,000'), PaymentMethod::Cash, null, $this->branch, CarbonImmutable::parse('2026-11-29'), $this->desk);

    Livewire::test(ViewPayment::class, ['record' => $payment->getRouteKey()])
        ->callAction('textReceipt')
        ->assertNotified('Receipt sent by SMS.');

    Livewire::test(ViewPayment::class, ['record' => $payment->getRouteKey()])
        ->callAction('textReceipt')
        ->assertNotified('The receipt was just texted. Try again in a minute.');

    $this->travel(61)->seconds();

    Livewire::test(ViewPayment::class, ['record' => $payment->getRouteKey()])
        ->callAction('textReceipt')
        ->assertNotified('Receipt sent by SMS.');

    Notification::assertSentToTimes($this->member, PaymentReceiptBySms::class, 2);
});
