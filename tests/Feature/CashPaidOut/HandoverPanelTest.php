<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\CashHandoverStatus;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\PanelUser;
use App\Filament\Staff\Resources\CashCounts\Pages\ListCashCounts;
use App\Filament\Staff\Resources\CashHandovers\Pages\ListCashHandovers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('5,000')]);
    $membership = Membership::sell(Member::factory()->for($this->main, 'homeBranch')->create(), $plan, CarbonImmutable::parse('2026-12-16'), $this->hana);
    Payment::receive($membership, Money::of('5,000'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-16'), $this->hana);
});

it('hands cash to the owner from the cash counts page, off the receptionist\'s count', function () {
    Livewire::test(ListCashCounts::class)
        ->callAction('handOver', ['branch_id' => $this->main->id, 'amount' => '3,000', 'kind' => 'to_staff', 'to_staff_id' => $this->owner->id])
        ->assertHasNoFormErrors()
        ->assertNotified('Handed over: 3,000.00 ETB.');

    expect(CashHandover::query()->sole()->to_staff_id)->toBe($this->owner->id)
        ->and(CashCount::expectedFor($this->hana, $this->main)->format())->toBe('2,000.00 ETB');
});

it('banks cash with its reference', function () {
    Livewire::test(ListCashHandovers::class)
        ->callAction('handOver', ['branch_id' => $this->main->id, 'amount' => '1,000', 'kind' => 'banked'])
        ->assertHasFormErrors(['bank_reference' => 'required']);

    Livewire::test(ListCashHandovers::class)
        ->callAction('handOver', ['branch_id' => $this->main->id, 'amount' => '1,000', 'kind' => 'banked', 'bank_reference' => 'CBE-77'])
        ->assertHasNoFormErrors();

    expect(CashHandover::query()->sole()->status())->toBe(CashHandoverStatus::Banked);
});

it('lets the owner confirm what they were handed, and the giver cancel until then', function () {
    $first = CashHandover::handTo($this->hana, $this->main, Money::of('1,000'), $this->owner);
    $second = CashHandover::handTo($this->hana, $this->main, Money::of('500'), $this->owner);

    Livewire::test(ListCashHandovers::class)
        ->assertCanSeeTableRecords([$first, $second])
        ->assertTableActionHidden('confirm', $first)
        ->callTableAction('cancel', $second, ['reason' => 'Wrong amount.']);

    $this->actingAs(PanelUser::query()->findOrFail($this->owner->user_id), 'staff_panel');
    app(CurrentStaff::class)->set($this->owner);

    Livewire::test(ListCashHandovers::class)
        ->callTableAction('confirm', $first)
        ->assertNotified('Confirmed.');

    expect($first->fresh()->status())->toBe(CashHandoverStatus::Confirmed)
        ->and($second->fresh()->status())->toBe(CashHandoverStatus::Cancelled);
});

it('keeps handovers from trainers', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Trainer);

    Livewire::test(ListCashHandovers::class)->assertForbidden();
});
