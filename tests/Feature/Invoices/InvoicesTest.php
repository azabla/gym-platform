<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Notifications\InvoiceSent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->receptionist->assignToBranches($this->main);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->locker = Charge::factory()->for($this->gym)->create(['name' => 'Locker for a month', 'price' => Money::of('300')]);
});

it('raises a numbered invoice from the price list and typed lines, logs it and tells the member', function () {
    $first = Invoice::raise($this->receptionist, $this->member, $this->main, [
        ['description' => 'Locker for a month', 'quantity' => 2, 'unit_price' => Money::of('300'), 'charge_id' => $this->locker->id],
        ['description' => 'Lost key', 'quantity' => 1, 'unit_price' => Money::of('150')],
    ], CarbonImmutable::parse('2026-12-31'), 'Paid by the end of the month');
    $second = Invoice::raise($this->receptionist, $this->member, $this->main, [
        ['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')],
    ]);

    expect($first->label())->toBe('INV-1')
        ->and($second->label())->toBe('INV-2')
        ->and($first->total->equals(Money::of('750')))->toBeTrue()
        ->and($first->issued_on->toDateString())->toBe('2026-12-16')
        ->and($first->lines()->orderBy('id')->get()->map(fn ($line): string => $line->description.' '.$line->amount->format())->all())
        ->toBe(['Locker for a month '.Money::of('600')->format(), 'Lost key '.Money::of('150')->format()])
        ->and($first->lines()->whereNotNull('charge_id')->count())->toBe(1);

    $logged = ActivityRecord::query()->where('action', ActivityAction::InvoiceRaised)->orderBy('id')->firstOrFail();
    expect($logged->details['invoice'])->toBe('INV-1')
        ->and($logged->details['lines'])->toBe(2);

    Notification::assertSentTo($this->member, InvoiceSent::class, fn (InvoiceSent $message): bool => str_contains($message->toSms($this->member), 'INV-1'));
});

it('refuses an invoice with no lines, a bad line, a past due date or another branch', function (Closure $raise, string $refusal) {
    expect(fn () => $raise($this))->toThrow(InvoiceRefused::class, $refusal);
    expect(Invoice::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with([
    'no lines' => [fn ($test) => Invoice::raise($test->receptionist, $test->member, $test->main, []), 'Add at least one line.'],
    'no description' => [fn ($test) => Invoice::raise($test->receptionist, $test->member, $test->main, [['description' => ' ', 'quantity' => 1, 'unit_price' => Money::of('50')]]), 'Say what each line is for.'],
    'quantity' => [fn ($test) => Invoice::raise($test->receptionist, $test->member, $test->main, [['description' => 'Towel', 'quantity' => 100, 'unit_price' => Money::of('50')]]), 'quantity is from 1 to 99'],
    'no price' => [fn ($test) => Invoice::raise($test->receptionist, $test->member, $test->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::zero()]]), 'Each line needs a price.'],
    'past due' => [fn ($test) => Invoice::raise($test->receptionist, $test->member, $test->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]], CarbonImmutable::parse('2026-12-15')), 'before today'],
    'other branch' => [fn ($test) => Invoice::raise($test->receptionist, $test->member, $test->bole, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]), 'Choose a branch you work at.'],
]);

it('cancels an unpaid invoice with a reason, flagged in the money log, only once', function () {
    $invoice = Invoice::raise($this->receptionist, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);

    expect(fn () => $invoice->cancel($manager, ' '))->toThrow(InvoiceRefused::class, 'Say why');

    $invoice->cancel($manager, 'Raised twice');

    expect($invoice->fresh()->cancelled_at)->not->toBeNull()
        ->and($invoice->fresh()->cancel_reason)->toBe('Raised twice')
        ->and(ActivityRecord::query()->where('action', ActivityAction::InvoiceCancelled)->count())->toBe(1)
        ->and(ActivityAction::InvoiceCancelled->isAlwaysFlagged())->toBeTrue()
        ->and(fn () => $invoice->cancel($manager, 'Again'))->toThrow(InvoiceRefused::class, 'already cancelled');
});
