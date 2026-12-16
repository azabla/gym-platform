<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->locker = Charge::factory()->for($this->gym)->create(['name' => 'Locker for a month', 'price' => Money::of('300')]);
    $this->route = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('repeats an invoice, raising the first now, and shows it on the invoice', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $id = $this->postJson(($this->route)('repeating-invoices.store'), [
        'member_id' => $this->member->id,
        'branch_id' => $this->main->id,
        'lines' => [['charge_id' => $this->locker->id]],
        'frequency' => 'monthly',
        'day' => 16,
        'due_after_days' => 5,
        'note' => 'Locker 12',
    ])
        ->assertCreated()
        ->assertJsonPath('data.total.formatted', Money::of('300')->format())
        ->assertJsonPath('data.lines.0.description', 'Locker for a month')
        ->assertJsonPath('data.frequency', 'monthly')
        ->assertJsonPath('data.day', 16)
        ->assertJsonPath('data.time', '08:00')
        ->assertJsonPath('data.next_run_at', '2027-01-16T05:00:00+00:00')
        ->assertJsonPath('data.invoices.0.number', 'INV-1')
        ->assertJsonPath('data.invoices.0.due_on', '2026-12-21')
        ->json('data.id');

    $this->getJson(($this->route)('invoices.show', ['invoice' => Invoice::query()->sole()->id]))
        ->assertJsonPath('data.repeating.id', $id);

    $this->postJson(($this->route)('repeating-invoices.store'), [
        'member_id' => $this->member->id,
        'branch_id' => $this->main->id,
        'lines' => [['charge_id' => $this->locker->id]],
        'frequency' => 'weekly',
        'day' => 4,
        'raise_now' => false,
    ])
        ->assertCreated()
        ->assertJsonPath('data.next_run_at', '2026-12-17T05:00:00+00:00')
        ->assertJsonCount(0, 'data.invoices');
});

it('refuses a weekday past 7, a branch they don\'t work at and an archived member', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $repeat = fn (array $changes): array => ['member_id' => $this->member->id, 'branch_id' => $this->main->id, 'lines' => [['charge_id' => $this->locker->id]], 'frequency' => 'weekly', 'day' => 1, ...$changes];

    $this->postJson(($this->route)('repeating-invoices.store'), $repeat(['day' => 8]))->assertUnprocessable()->assertJsonValidationErrors('day');
    $this->postJson(($this->route)('repeating-invoices.store'), $repeat(['branch_id' => $this->bole->id]))->assertUnprocessable()->assertJsonValidationErrors('branch_id');
    $this->member->delete();
    $this->postJson(($this->route)('repeating-invoices.store'), $repeat([]))->assertUnprocessable()->assertJsonValidationErrors('member_id');

    expect(RepeatingInvoice::query()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(0);
});

it('lists repeats at the staff member\'s branches, changes one and stops it', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $lines = [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')]];
    $atMain = RepeatingInvoice::start($owner, $this->member, $this->main, $lines, new Repetition('monthly', 1, '08:00', 'Africa/Addis_Ababa', '2026-12-17'));
    $atBole = RepeatingInvoice::start($owner, Member::factory()->for($this->bole, 'homeBranch')->create(), $this->bole, $lines, new Repetition('monthly', 1, '08:00', 'Africa/Addis_Ababa', '2026-12-17'));

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson(($this->route)('repeating-invoices.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $atMain->id);
    $this->getJson(($this->route)('repeating-invoices.show', ['repeating_invoice' => $atBole->id]))->assertForbidden();

    $this->patchJson(($this->route)('repeating-invoices.update', ['repeating_invoice' => $atMain->id]), [
        'lines' => [['description' => 'Locker for a month', 'unit_price' => '350']],
        'frequency' => 'weekly',
        'day' => 1,
    ])
        ->assertOk()
        ->assertJsonPath('data.total.formatted', Money::of('350')->format())
        ->assertJsonPath('data.frequency', 'weekly')
        ->assertJsonPath('data.next_run_at', '2026-12-21T05:00:00+00:00')
        ->assertJsonPath('data.due_after_days', 7);

    $this->patchJson(($this->route)('repeating-invoices.update', ['repeating_invoice' => $atMain->id]), ['day' => 2])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('frequency');

    $this->postJson(($this->route)('repeating-invoices.stop', ['repeating_invoice' => $atMain->id]), ['reason' => 'Gave the locker back'])
        ->assertOk()
        ->assertJsonPath('data.stopped', true)
        ->assertJsonPath('data.stop_reason', 'Gave the locker back')
        ->assertJsonPath('data.next_run_at', null);

    $this->getJson(($this->route)('repeating-invoices.index', ['status' => 'running']))->assertJsonCount(0, 'data');
    $this->getJson(($this->route)('repeating-invoices.index', ['status' => 'stopped']))->assertJsonCount(1, 'data');

    actingAsStaff($this->gym, StaffRole::Accountant, $this->main);
    $this->getJson(($this->route)('repeating-invoices.show', ['repeating_invoice' => $atMain->id]))->assertOk();
    $this->patchJson(($this->route)('repeating-invoices.update', ['repeating_invoice' => $atMain->id]), ['due_after_days' => 3])->assertForbidden();
});
