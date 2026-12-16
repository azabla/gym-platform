<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Organizations\Models\Organization;
use Database\Seeders\DemoInvoicesSeeder;
use Illuminate\Support\Facades\Notification;

it('keeps a price list, an invoice part paid at the desk, one open for the app, one overdue and a repeat, adds nothing when run again, and tells no member', function () {
    $this->seed();
    Notification::fake();
    $this->seed(DemoInvoicesSeeder::class);
    $this->seed(DemoInvoicesSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $invoices = Invoice::query()->orderBy('number')->get();

    expect(Charge::query()->orderBy('name')->pluck('name')->all())->toBe(['Locker for a month', 'Lost key', 'Towel'])
        ->and($invoices)->toHaveCount(3)
        ->and($invoices[0]->statusWith(Payment::balanceOf($invoices[0])))->toBe(InvoiceStatus::PartPaid)
        ->and(Payment::balanceOf($invoices[0])->balanceDue->toDecimal())->toBe('150.00')
        ->and($invoices[1]->statusWith(Payment::balanceOf($invoices[1])))->toBe(InvoiceStatus::Open)
        ->and(Invoice::query()->overdueOn(Organization::query()->where('slug', 'demo-gym')->sole()->today())->count())->toBe(1)
        ->and(RepeatingInvoice::query()->running()->count())->toBe(1);

    Notification::assertNothingSent();
});
