<?php

declare(strict_types=1);

use App\Dashboards\StaffDashboard;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Widgets\MoneyOverview;
use App\Reports\DailyClosing;
use App\Reports\MembersWhoOweReport;
use App\Reports\PaymentsReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->today = CarbonImmutable::parse('2026-12-16');
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->invoice = Invoice::raise($this->owner, $this->member, $this->main, [
        ['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')],
        ['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')],
    ]);
});

it('takes an invoice in parts, never more than is owed, and counts what is left as owed', function () {
    $payment = Payment::receive($this->invoice, Money::of('200'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner);

    expect($payment->member_id)->toBe($this->member->id)
        ->and($payment->paidForName())->toBe('Invoice INV-1')
        ->and(Payment::balanceOf($this->invoice)->balanceDue)->toEqual(Money::of('150'))
        ->and(Payment::balancesDueOf([$this->member->id])[$this->member->id])->toEqual(Money::of('150'))
        ->and(MembersWhoOweReport::owing(null))->toBe([$this->member->id => 15000])
        ->and(fn () => Payment::receive($this->invoice, Money::of('151'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner))
        ->toThrow(PaymentRefused::class);

    Payment::receive($this->invoice, Money::of('150'), PaymentMethod::Telebirr, 'TB123', $this->main, $this->today, $this->owner);

    expect(Payment::balanceOf($this->invoice)->balanceDue->isZero())->toBeTrue()
        ->and(MembersWhoOweReport::owing(null))->toBe([]);
});

it('refuses to cancel an invoice something is paid on, until the payment is voided', function () {
    $payment = Payment::receive($this->invoice, Money::of('50'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner);

    expect(fn () => $this->invoice->cancel($this->owner, 'Raised by mistake'))->toThrow(InvoiceRefused::class, 'Something is paid');

    $payment->void($this->owner, 'Wrong member');
    $this->invoice->cancel($this->owner, 'Raised by mistake');

    expect(Payment::balancesDueOf([$this->member->id]))->toBe([])
        ->and(fn () => Payment::receive($this->invoice->fresh(), Money::of('50'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner))
        ->toThrow(PaymentRefused::class, 'This invoice is cancelled');
});

it('adds invoices to the dashboard, the daily closing and the payments report', function () {
    Payment::receive($this->invoice, Money::of('300'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner);

    expect(app(StaffDashboard::class)->money($this->today, $this->today, null)['invoices_net'])->toEqual(Money::of('300'));

    $figures = (new DailyClosing($this->gym, $this->main, $this->today))->figures();
    expect($figures['invoices_raised'])->toBe(1)
        ->and($figures['invoices_taken'])->toEqual(Money::of('300'));

    $rows = iterator_to_array((new PaymentsReport(new ReportPeriod($this->gym, $this->today, $this->today)))->rows(), false);
    expect(array_column($rows, 5))->toBe(['Invoice INV-1']);

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(MoneyOverview::class)->assertSee(['Taken on invoices', '300.00 ETB']);
});
