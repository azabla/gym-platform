<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymInvoiceExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\PlatformBill;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Extras with a price are charged on the gym's invoices, a line each (ADR 0083).
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->admin = User::factory()->create();
    $this->plan = PlatformPlan::factory()->including([Feature::Shop], [Limit::Members->value => 100])->create([
        'name' => 'Starter', 'monthly_price' => Money::of('1,000'), 'extra_branch_price' => Money::zero(), 'discount_3_months' => 5, 'discount_6_months' => 10, 'discount_12_months' => 15,
    ]);
    $this->bill = fn (int $months, string $from = '2027-01-01'): GymSubscription => GymSubscription::start($this->gym, new SubscriptionTerms($this->plan, monthsPerInvoice: $months), firstBillingDay: CarbonImmutable::parse($from));
    $this->give = fn (ExtraTerms $terms): GymExtra => GymExtra::give($this->gym, $terms, 'Promised.', $this->admin);
    $this->issue = function (string $on = '2026-12-28'): GymInvoice {
        $this->travelTo(CarbonImmutable::parse($on.' 10:00', 'Africa/Addis_Ababa'));

        return GymInvoice::issueNext($this->gym);
    };
    $this->day = fn (string $day): CarbonImmutable => CarbonImmutable::parse($day);
});

it('adds a paid extra to the invoice, leaving the discount to the plan', function (int $months, string $plan, string $extra, string $total, string $vat) {
    ($this->bill)($months);
    ($this->give)(ExtraTerms::more(Limit::Members, 50, monthlyPrice: Money::of('300')));
    ($this->give)(ExtraTerms::feature(Feature::Classes));

    $invoice = ($this->issue)();
    $line = $invoice->extras()->sole();

    expect($line->name())->toBe('Members: 50 more')
        ->and($line->months)->toBe($months)
        ->and($line->amount->toDecimal())->toBe($extra)
        ->and($invoice->total->subtract($line->amount)->toDecimal())->toBe($plan)
        ->and($invoice->total->toDecimal())->toBe($total)
        ->and($invoice->vat->toDecimal())->toBe($vat);
})->with([
    'a month' => [1, '1000.00', '300.00', '1300.00', '169.57'],
    '3 months' => [3, '2850.00', '900.00', '3750.00', '489.13'],
    '6 months' => [6, '5400.00', '1800.00', '7200.00', '939.13'],
    'a year' => [12, '10200.00', '3600.00', '13800.00', '1800.00'],
]);

it('charges for the months that start while the extra runs', function (string $lastDay, ?int $months, ?string $paidUntil) {
    ($this->bill)(3);
    ($this->give)(ExtraTerms::feature(Feature::Classes, ($this->day)($lastDay), Money::of('300')));

    $invoice = ($this->issue)();
    $line = $invoice->extras()->first();

    expect($line?->months)->toBe($months)
        ->and($line?->paid_until->toDateString())->toBe($paidUntil)
        ->and($invoice->total->toDecimal())->toBe(Money::of('2,850')->add(Money::of('300')->multiply($months ?? 0))->toDecimal());
})->with([
    'ending before the period' => ['2026-12-31', null, null],
    'ending on its first day' => ['2027-01-01', 1, '2027-01-31'],
    'ending in its second month' => ['2027-02-15', 2, '2027-02-28'],
    'ending long after' => ['2027-12-31', 3, '2027-03-31'],
]);

it('charges what it always did without a paid extra', function () {
    ($this->bill)(3);
    ($this->give)(ExtraTerms::feature(Feature::Classes));

    $invoice = ($this->issue)();

    expect($invoice->total->toDecimal())->toBe('2850.00')
        ->and($invoice->vat->toDecimal())->toBe('371.74')
        ->and(GymInvoiceExtra::query()->count())->toBe(0);
});

it('stops charging for what the plan includes by now, and keeps the line as it was', function () {
    $subscription = ($this->bill)(1);
    ($this->give)(ExtraTerms::feature(Feature::Classes, monthlyPrice: Money::of('300')));
    $first = ($this->issue)();

    $bigger = PlatformPlan::factory()->create(['monthly_price' => Money::of('4,000'), 'extra_branch_price' => Money::zero()]);
    $subscription->refresh()->change(new SubscriptionTerms($bigger), $this->admin);
    $second = ($this->issue)('2027-01-28');

    expect($first->extras()->sole()->amount->toDecimal())->toBe('300.00')
        ->and($second->extras()->count())->toBe(0)
        ->and($second->total->toDecimal())->toBe('4000.00');
});

it('lasts to the end of the time it was invoiced for when ended early', function () {
    ($this->bill)(1);
    $extra = ($this->give)(ExtraTerms::feature(Feature::Classes, monthlyPrice: Money::of('300')));
    $invoice = ($this->issue)();

    $extra->end('They stopped classes.', $this->admin);
    expect($extra->refresh()->ends_on?->toDateString())->toBe('2027-01-31')
        ->and(fn () => $extra->end('Again.', $this->admin))->toThrow(BillingRefused::class, 'can\'t end sooner')
        ->and(($this->issue)('2027-01-28')->extras()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Africa/Addis_Ababa'));
    $invoice->void($this->admin, 'A mistake.');
    $extra->end('They stopped classes.', $this->admin);
    expect($extra->refresh()->ends_on?->toDateString())->toBe('2026-12-28');
});

it('shows the extras on the owner\'s bill and on the printed invoice', function () {
    ($this->bill)(3);
    ($this->give)(ExtraTerms::more(Limit::Members, 50, monthlyPrice: Money::of('300')));
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(PlatformBill::class)
        ->assertSeeInOrder(['From 1 January 2027: 3,750.00 ETB', 'Of which extras', 'Members: 50 more · 3 months × 300.00 ETB = 900.00 ETB']);

    $invoice = ($this->issue)();
    $this->get(route('platform-bill.invoice', $invoice->id))
        ->assertOk()
        ->assertSeeTextInOrder(['3,000.00 ETB', '5% off for paying 3 months at once', '−150.00 ETB', 'Extra (Members: 50 more) · 3 months × 300.00 ETB', '900.00 ETB', 'Total', '3,750.00 ETB', '489.13 ETB']);
});
