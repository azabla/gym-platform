<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Exceptions\ShopSaleRefused;
use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Notifications\InvoiceSent;
use App\Notifications\PaymentSucceeded;
use App\Reports\DailyClosing;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->desk = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->desk->assignToBranches($this->main);
    $this->manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $this->manager->assignToBranches($this->main);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->water = Product::factory()->for($this->gym)->create(['name' => 'Water 500 ml', 'price' => Money::of('25'), 'cost_minor' => 1500]);
    $this->bar = Product::factory()->for($this->gym)->create(['name' => 'Protein bar', 'price' => Money::of('120'), 'cost_minor' => null]);
    StockMovement::receive($this->manager, $this->main, [['product' => $this->water, 'quantity' => 24], ['product' => $this->bar, 'quantity' => 3]]);
});

it('sells to a walk-in for cash: stock out, one payment naming no member, in the cash count and Daily closing, telling nobody', function () {
    $sale = ShopSale::sell($this->desk, $this->main, null, [
        ['product' => $this->water, 'quantity' => 1],
        ['product' => $this->bar, 'quantity' => 1],
        ['product' => $this->water, 'quantity' => 1],
    ], PaymentMethod::Cash);

    $payment = Payment::query()->sole();
    expect($sale->label())->toBe('SALE-1')
        ->and($sale->total)->toEqual(Money::of('170'))
        ->and($sale->lines()->get()->map(fn ($line): string => "{$line->quantity} {$line->description}")->all())->toBe(['2 Water 500 ml', '1 Protein bar'])
        ->and($sale->lines()->first()?->cost())->toEqual(Money::of('30'))
        ->and(StockMovement::levelOf($this->water, $this->main))->toBe(22)
        ->and($payment->shop_sale_id)->toBe($sale->id)
        ->and($payment->member_id)->toBeNull()
        ->and($payment->paidForName())->toBe('Sale SALE-1')
        ->and($payment->canTextReceipt())->toBeFalse()
        ->and(Payment::balanceOf($sale)->balanceDue->isZero())->toBeTrue()
        ->and(CashCount::expectedFor($this->desk, $this->main))->toEqual(Money::of('170'));

    $closing = (new DailyClosing($this->gym, $this->main, CarbonImmutable::parse('2026-12-16')))->figures();
    expect($closing['shop_sales'])->toBe(1)
        ->and($closing['shop_taken'])->toEqual(Money::of('170'));

    $logged = ActivityRecord::query()->where('action', ActivityAction::ShopSaleRecorded)->sole();
    expect(MoneyLogText::of($logged))->toBe('Sale SALE-1 of '.Money::of('170')->format().' to a walk-in, 3 items');

    Notification::assertNothingSent();
});

it('sells to a member, who gets the receipt as for any payment', function () {
    ShopSale::sell($this->desk, $this->main, $this->member, [['product' => $this->bar, 'quantity' => 1]], PaymentMethod::Telebirr, 'TB12345');

    expect(Payment::query()->sole()->member_id)->toBe($this->member->id);
    Notification::assertSentTo($this->member, PaymentSucceeded::class, fn (PaymentSucceeded $message): bool => ($message->toArray($this->member)['data']['shop_sale_id'] ?? null) === (string) ShopSale::query()->sole()->id);
});

it('voids a sale: its payment voided, the stock back, logged and flagged; its payment alone can\'t be voided', function () {
    $sale = ShopSale::sell($this->desk, $this->main, null, [['product' => $this->water, 'quantity' => 2]], PaymentMethod::Cash);
    $payment = Payment::query()->sole();

    expect(fn () => $payment->void($this->manager, 'Mistake'))->toThrow(PaymentRefused::class, 'Void the sale instead');

    $sale->void($this->manager, 'Brought back unopened');

    expect($payment->refresh()->voided_at)->not->toBeNull()
        ->and(StockMovement::levelOf($this->water, $this->main))->toBe(24)
        ->and(CashCount::expectedFor($this->desk, $this->main)->isZero())->toBeTrue()
        ->and(ActivityRecord::query()->where('action', ActivityAction::ShopSaleVoided)->sole()->flagged)->toBeTrue()
        ->and(fn () => $sale->void($this->manager, 'Again'))->toThrow(ShopSaleRefused::class, 'already voided');
});

it('sells to a member to pay later: an invoice with the same lines, owed by the member, its payments on the invoice', function () {
    $sale = ShopSale::sellOnInvoice($this->desk, $this->main, $this->member, [['product' => $this->water, 'quantity' => 2], ['product' => $this->bar, 'quantity' => 1]], CarbonImmutable::parse('2026-12-31'));

    $invoice = Invoice::query()->sole();
    expect($sale->invoice_id)->toBe($invoice->id)
        ->and($invoice->member_id)->toBe($this->member->id)
        ->and($invoice->total)->toEqual(Money::of('170'))
        ->and($invoice->due_on?->toDateString())->toBe('2026-12-31')
        ->and($invoice->lines()->get()->map(fn ($line): string => "{$line->quantity} {$line->description} {$line->unit_price->format()}")->all())
        ->toBe(['2 Water 500 ml '.Money::of('25')->format(), '1 Protein bar '.Money::of('120')->format()])
        ->and(StockMovement::levelOf($this->water, $this->main))->toBe(22)
        ->and(Payment::query()->count())->toBe(0)
        ->and(Payment::balancesDueOf([$this->member->id])[$this->member->id])->toEqual(Money::of('170'))
        ->and(CashCount::expectedFor($this->desk, $this->main)->isZero())->toBeTrue()
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::ShopSaleRecorded)->sole()))
        ->toBe('Sale SALE-1 of '.Money::of('170')->format().' to '.$this->member->full_name.', 3 items, to pay later on INV-1');
    Notification::assertSentTo($this->member, InvoiceSent::class);

    expect(fn () => Payment::receive($sale, Money::of('170'), PaymentMethod::Cash, null, $this->main, $this->gym->today(), $this->desk))
        ->toThrow(PaymentRefused::class, 'Take the payment on the invoice.');

    Payment::receive($invoice, Money::of('100'), PaymentMethod::Cash, null, $this->main, $this->gym->today(), $this->desk);
    expect(Payment::balancesDueOf([$this->member->id])[$this->member->id])->toEqual(Money::of('70'));
});

it('voids a sale on an invoice by cancelling the invoice, only while nothing is paid on it; the invoice alone can\'t be cancelled', function () {
    $sale = ShopSale::sellOnInvoice($this->desk, $this->main, $this->member, [['product' => $this->water, 'quantity' => 2]]);
    $invoice = Invoice::query()->sole();

    expect(fn () => $invoice->cancel($this->manager, 'Mistake'))->toThrow(InvoiceRefused::class, 'This invoice is for shop sale SALE-1. Void the sale instead');

    $payment = Payment::receive($invoice, Money::of('20'), PaymentMethod::Cash, null, $this->main, $this->gym->today(), $this->desk);
    expect(fn () => $sale->void($this->manager, 'Brought back'))->toThrow(ShopSaleRefused::class, 'Something is paid on its invoice INV-1.')
        ->and($sale->refresh()->voided_at)->toBeNull();

    $payment->void($this->manager, 'Wrong sale');
    $sale->void($this->manager, 'Brought back');

    expect($invoice->refresh()->cancelled_at)->not->toBeNull()
        ->and($sale->refresh()->voided_at)->not->toBeNull()
        ->and(StockMovement::levelOf($this->water, $this->main))->toBe(24)
        ->and(Payment::balancesDueOf([$this->member->id])[$this->member->id] ?? Money::zero())->toEqual(Money::zero());
});

it('refuses to put more than 99 of a product on an invoice', function () {
    StockMovement::receive($this->manager, $this->main, [['product' => $this->water, 'quantity' => 100]]);

    expect(fn () => ShopSale::sellOnInvoice($this->desk, $this->main, $this->member, [['product' => $this->water, 'quantity' => 100]]))
        ->toThrow(InvoiceRefused::class, 'from 1 to 99');
    expect(ShopSale::query()->count())->toBe(0);
});

it('refuses a sale of more than the branch has, an archived product, at another branch or online', function (Closure $sell, string $exception, string $refusal) {
    expect(fn () => $sell($this))->toThrow($exception, $refusal);
    expect(ShopSale::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0)
        ->and(StockMovement::levelOf($this->bar, $this->main))->toBe(3);
})->with([
    'not enough' => [fn ($test) => ShopSale::sell($test->desk, $test->main, null, [['product' => $test->bar, 'quantity' => 4]], PaymentMethod::Cash), StockRefused::class, 'Only 3 Protein bar left at Main.'],
    'none at the branch' => [function ($test) {
        $test->desk->assignToBranches($test->main, $test->bole);

        return ShopSale::sell($test->desk, $test->bole, null, [['product' => $test->bar, 'quantity' => 1]], PaymentMethod::Cash);
    }, StockRefused::class, 'No Protein bar left at Bole.'],
    'archived' => [function ($test) {
        $test->bar->delete();

        return ShopSale::sell($test->desk, $test->main, null, [['product' => $test->bar, 'quantity' => 1]], PaymentMethod::Cash);
    }, StockRefused::class, 'Protein bar is archived.'],
    'another branch' => [fn ($test) => ShopSale::sell($test->desk, $test->bole, null, [['product' => $test->bar, 'quantity' => 1]], PaymentMethod::Cash), StockRefused::class, 'Choose a branch you work at.'],
    'online' => [fn ($test) => ShopSale::sell($test->desk, $test->main, null, [['product' => $test->bar, 'quantity' => 1]], PaymentMethod::Chapa), ShopSaleRefused::class, 'Take it in cash'],
    'no lines' => [fn ($test) => ShopSale::sell($test->desk, $test->main, null, [], PaymentMethod::Cash), ShopSaleRefused::class, 'Add at least one product.'],
]);
