<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Staff\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
});

it('raises an invoice from the member page, from the price list and typed, and takes part of it', function () {
    $desk = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $locker = Charge::factory()->for($this->gym)->create(['name' => 'Locker for a month', 'price' => Money::of('300')]);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('raiseInvoice', [
            'lines' => [
                ['charge_id' => $locker->id, 'description' => 'Locker for a month', 'quantity' => 2, 'unit_price' => '300'],
                ['charge_id' => null, 'description' => 'Lost key', 'quantity' => 1, 'unit_price' => '150'],
            ],
            'branch_id' => $this->main->id,
            'due_on' => '2026-12-31',
            'note' => 'By the end of the month',
        ])
        ->assertHasNoActionErrors();
    $undoRepeaterFake();

    $invoice = Invoice::query()->sole();
    expect($invoice->total)->toEqual(Money::of('750'))
        ->and($invoice->issued_by_staff_id)->toBe($desk->id)
        ->and($invoice->lines()->count())->toBe(2);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee(['INV-1', 'Lost key', 'Locker for a month', '750.00 ETB'])
        ->assertActionHidden('cancel')
        ->callAction('takePayment', ['amount' => '500', 'method' => 'cash', 'branch_id' => $this->main->id, 'paid_on' => '2026-12-16'])
        ->assertHasNoActionErrors();

    expect(Payment::balanceOf($invoice)->balanceDue)->toEqual(Money::of('250'));

    Livewire::test(ListInvoices::class)
        ->filterTable('status', 'part_paid')
        ->assertCanSeeTableRecords([$invoice])
        ->filterTable('status', 'open')
        ->assertCanNotSeeTableRecords([$invoice]);
});

it('lets a manager cancel an unpaid invoice with a reason, and lists overdue ones', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $overdue = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]], CarbonImmutable::parse('2026-12-20'));
    $paid = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]], CarbonImmutable::parse('2026-12-20'));
    Payment::receive($paid, Money::of('50'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $owner);
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'Africa/Addis_Ababa'));

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ListInvoices::class)
        ->filterTable('overdue', true)
        ->assertCanSeeTableRecords([$overdue])
        ->assertCanNotSeeTableRecords([$paid]);

    Livewire::test(ViewInvoice::class, ['record' => $overdue->getRouteKey()])
        ->callAction('cancel', ['reason' => 'Raised to the wrong member'])
        ->assertHasNoActionErrors();

    expect($overdue->fresh()->cancelled_at)->not->toBeNull();
});

it('shows staff only the invoices of their branches, and keeps trainers out', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $atBole = Invoice::raise($owner, $this->member, $this->bole, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    $atMain = Invoice::raise($owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);

    actingAsStaffInPanel($this->gym, StaffRole::Accountant, $this->main);
    Livewire::test(ListInvoices::class)
        ->assertCanSeeTableRecords([$atMain])
        ->assertCanNotSeeTableRecords([$atBole]);
    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])->assertActionHidden('raiseInvoice');

    actingAsStaffInPanel($this->gym, StaffRole::Trainer, $this->main);
    $this->get(InvoiceResource::getUrl('index'))->assertForbidden();
});
