<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Notifications\Sms\SmsChannel;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Notifications\InvoiceReminder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->raise = fn (string $dueOn, ?Member $member = null): Invoice => Invoice::raise($this->owner, $member ?? $this->member, $this->main, [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')]], CarbonImmutable::parse($dueOn));
    $this->remindAt = function (string $at): void {
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa'));
        $this->artisan('notifications:send-pack-reminders')->assertSuccessful();
        actingAsOrganization($this->gym);
    };
    $this->reminders = fn (): array => collect(Notification::sent($this->member, InvoiceReminder::class))
        ->map(fn (InvoiceReminder $reminder): string => $reminder->databaseType($this->member))->all();
});

it('reminds the member 3 days before an invoice is due, on the day and 3 days after, once each, by SMS without the app', function () {
    $invoice = ($this->raise)('2026-12-20');
    Payment::receive($invoice, Money::of('100'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $this->owner);
    Notification::fake();

    ($this->remindAt)('2026-12-17 08:00');
    expect(($this->reminders)())->toBe([]);

    ($this->remindAt)('2026-12-17 09:00');
    ($this->remindAt)('2026-12-17 15:00');
    ($this->remindAt)('2026-12-20 09:00');
    ($this->remindAt)('2026-12-22 09:00');
    ($this->remindAt)('2026-12-23 09:00');

    expect(($this->reminders)())->toBe(['invoice_due_soon', 'invoice_due_today', 'invoice_overdue']);

    Notification::assertSentTo($this->member, InvoiceReminder::class, function (InvoiceReminder $reminder): bool {
        $sms = $reminder->toSms($this->member);

        return $reminder->databaseType($this->member) === 'invoice_overdue'
            && in_array(SmsChannel::class, $reminder->via($this->member), true)
            && str_contains($sms, 'INV-1') && str_contains($sms, Money::of('200')->format());
    });
});

it('doesn\'t remind about a paid or cancelled invoice, one with no due date, an archived member\'s or at a paused gym', function () {
    $paid = ($this->raise)('2026-12-19');
    Payment::receive($paid, Money::of('300'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $this->owner);
    ($this->raise)('2026-12-19')->cancel($this->owner, 'Raised by mistake');
    Invoice::raise($this->owner, $this->member, $this->main, [['description' => 'Towel', 'quantity' => 1, 'unit_price' => Money::of('50')]]);
    $archived = Member::factory()->for($this->main, 'homeBranch')->create();
    ($this->raise)('2026-12-19', $archived);
    $archived->delete();
    Notification::fake();

    ($this->remindAt)('2026-12-16 09:00');
    expect(Notification::sent($archived, InvoiceReminder::class))->toHaveCount(0)
        ->and(($this->reminders)())->toBe([]);

    ($this->raise)('2026-12-22');
    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();
    ($this->remindAt)('2026-12-19 09:00');

    expect(($this->reminders)())->toBe([]);
});
