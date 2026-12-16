<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use App\Filament\Staff\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Staff\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\RepeatingInvoices\Pages\ListRepeatingInvoices;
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
    $this->locker = [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of('300')]];
});

it('raises an invoice now and repeats it from the member page', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('raiseInvoice', [
            'lines' => [['charge_id' => null, 'description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => '300']],
            'branch_id' => $this->main->id,
            'repeats' => true,
            'frequency' => 'monthly',
            'day' => 16,
            'due_after_days' => 5,
        ])
        ->assertHasNoActionErrors();
    $undoRepeaterFake();

    $repeating = RepeatingInvoice::query()->sole();
    $invoice = Invoice::query()->sole();

    expect($invoice->repeating_invoice_id)->toBe($repeating->id)
        ->and($invoice->due_on?->toDateString())->toBe('2026-12-21')
        ->and($repeating->due_after_days)->toBe(5)
        ->and($repeating->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2027-01-16 08:00');

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee('every month on day 16');

    Livewire::test(ListInvoices::class)
        ->filterTable('repeating', $repeating->id)
        ->assertCanSeeTableRecords([$invoice]);
});

it('lists repeats at the staff member\'s branches, and changes and stops one', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $atMain = RepeatingInvoice::start($owner, $this->member, $this->main, $this->locker, new Repetition('monthly', 1, '08:00', 'Africa/Addis_Ababa', '2026-12-17'));
    $atBole = RepeatingInvoice::start($owner, Member::factory()->for($this->bole, 'homeBranch')->create(), $this->bole, $this->locker, new Repetition('monthly', 1, '08:00', 'Africa/Addis_Ababa', '2026-12-17'));

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ListRepeatingInvoices::class)
        ->assertCanSeeTableRecords([$atMain])
        ->assertCanNotSeeTableRecords([$atBole])
        ->callTableAction('change', $atMain, [
            'lines' => [['charge_id' => null, 'description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => '350']],
            'frequency' => 'weekly',
            'day' => 1,
            'due_after_days' => 3,
            'note' => null,
        ])
        ->assertHasNoTableActionErrors()
        ->callTableAction('stop', $atMain, ['reason' => 'Gave the locker back'])
        ->assertHasNoTableActionErrors();
    $undoRepeaterFake();

    $atMain->refresh();
    expect($atMain->total)->toEqual(Money::of('350'))
        ->and($atMain->frequency)->toBe('weekly')
        ->and($atMain->due_after_days)->toBe(3)
        ->and($atMain->stopped_at)->not->toBeNull()
        ->and($atMain->stop_reason)->toBe('Gave the locker back');

    Livewire::test(ListRepeatingInvoices::class)
        ->assertCanNotSeeTableRecords([$atMain])
        ->filterTable('status', 'stopped')
        ->assertCanSeeTableRecords([$atMain])
        ->assertTableActionHidden('stop', $atMain);
});

it('lets an accountant see repeats but not change or stop them', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $repeating = RepeatingInvoice::start($owner, $this->member, $this->main, $this->locker, new Repetition('monthly', 1, '08:00', 'Africa/Addis_Ababa', '2026-12-17'));

    actingAsStaffInPanel($this->gym, StaffRole::Accountant, $this->main);

    Livewire::test(ListRepeatingInvoices::class)
        ->assertCanSeeTableRecords([$repeating])
        ->assertTableActionHidden('change', $repeating)
        ->assertTableActionHidden('stop', $repeating);
});
