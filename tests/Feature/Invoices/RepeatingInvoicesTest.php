<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use App\Reports\MoneyLogText;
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
    $this->lines = [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')]];
    $this->monthly = fn (int $day = 1): Repetition => new Repetition('monthly', $day, RepeatingInvoice::RAISED_AT, 'Africa/Addis_Ababa', '2026-12-16');
    $this->start = fn (?Repetition $repetition = null): RepeatingInvoice => RepeatingInvoice::start($this->receptionist, $this->member, $this->main, $this->lines, $repetition ?? ($this->monthly)(), 5, 'Locker 12');
    $this->raiseAt = function (string $at): void {
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa'));
        app(CurrentOrganization::class)->clear();
        $this->artisan('invoices:raise-due');
        actingAsOrganization($this->gym);
    };
});

it('raises an invoice on its day, once, due the days after, and links it to the repeat', function () {
    $repeating = ($this->start)();

    expect($repeating->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2027-01-01 08:00');

    ($this->raiseAt)('2026-12-31 23:00');
    expect(Invoice::query()->count())->toBe(0);

    ($this->raiseAt)('2027-01-01 09:00');
    ($this->raiseAt)('2027-01-01 10:00');

    $invoice = Invoice::query()->sole();
    expect($invoice->repeating_invoice_id)->toBe($repeating->id)
        ->and($invoice->member_id)->toBe($this->member->id)
        ->and($invoice->total->equals(Money::of('300')))->toBeTrue()
        ->and($invoice->due_on?->toDateString())->toBe('2027-01-06')
        ->and($invoice->note)->toBe('Locker 12')
        ->and($repeating->fresh()?->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2027-02-01 08:00');

    $logged = ActivityRecord::query()->where('action', ActivityAction::InvoiceRaised)->sole();
    expect($logged->details['repeating'])->toBeTrue();

    ($this->raiseAt)('2027-02-01 08:30');
    expect(Invoice::query()->count())->toBe(2);
});

it('logs starting, changing and stopping it, in words the panel can translate', function () {
    $repeating = ($this->start)();
    $repeating->change($this->receptionist, [
        'lines' => [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('350')]],
        'repetition' => new Repetition('weekly', 1, RepeatingInvoice::RAISED_AT, 'Africa/Addis_Ababa', '2026-12-16'),
    ]);
    $repeating->stop($this->receptionist, 'Gave the locker back');

    $lines = ActivityRecord::query()->orderBy('id')->get()->map(fn (ActivityRecord $record): string => MoneyLogText::of($record))->all();

    expect($lines)->toHaveCount(3)
        ->and($lines[0])->toContain('every month on day 1')->toContain(Money::of('300')->format())
        ->and($lines[1])->toContain('every Monday')->toContain(Money::of('350')->format())
        ->and($lines[2])->toContain('stopped: Gave the locker back')
        ->and($repeating->fresh()?->next_run_at)->toBeNull();

    ($this->raiseAt)('2027-01-01 09:00');
    expect(Invoice::query()->count())->toBe(0);
});

it('raises nothing while the gym is paused and doesn\'t make up the runs missed', function () {
    $repeating = ($this->start)();
    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();

    ($this->raiseAt)('2027-01-01 09:00');
    $this->gym->forceFill(['suspended_at' => null])->save();
    ($this->raiseAt)('2027-01-03 09:00');

    expect(Invoice::query()->count())->toBe(0)
        ->and($repeating->fresh()?->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d'))->toBe('2027-02-01');
});

it('stops by itself when the member is archived or who set it up leaves the branch', function () {
    $forTheMember = ($this->start)();
    $this->member->delete();
    $other = Member::factory()->for($this->main, 'homeBranch')->create();
    $forTheOther = RepeatingInvoice::start($this->receptionist, $other, $this->main, $this->lines, ($this->monthly)());
    $this->receptionist->branches()->detach();

    ($this->raiseAt)('2027-01-01 09:00');

    expect(Invoice::query()->count())->toBe(0)
        ->and($forTheMember->fresh()?->stop_reason)->toBe('The member is archived.')
        ->and($forTheOther->fresh()?->stop_reason)->toBe('Who set it up no longer works at the branch.');
});

it('refuses to start for an archived member, another branch or no lines', function (Closure $start, string $refusal) {
    expect(fn () => $start($this))->toThrow(InvoiceRefused::class, $refusal);
    expect(RepeatingInvoice::query()->count())->toBe(0);
})->with([
    'archived member' => [function ($test) {
        $test->member->delete();

        return RepeatingInvoice::start($test->receptionist, $test->member, $test->main, $test->lines, ($test->monthly)());
    }, 'This member is archived.'],
    'another branch' => [fn ($test) => RepeatingInvoice::start($test->receptionist, $test->member, $test->bole, $test->lines, ($test->monthly)()), 'Choose a branch you work at.'],
    'no lines' => [fn ($test) => RepeatingInvoice::start($test->receptionist, $test->member, $test->main, [], ($test->monthly)()), 'Add at least one line.'],
]);
