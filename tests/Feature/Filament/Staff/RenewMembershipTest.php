<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->desk = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->branch);
    $this->monthly = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,500')]);
    $this->member = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->current = Membership::sell($this->member, $this->monthly, CarbonImmutable::parse('2026-11-10'), $this->desk);
});

it('renews the same plan from the day after the current one ends, taking the payment at once', function () {
    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->assertActionVisible('renew')
        ->mountAction('renew')
        ->assertMountedActionModalSee('Monthly again, from')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $renewed = Membership::query()->whereBelongsTo($this->member)->latest('id')->firstOrFail();
    $payment = Payment::query()->where('membership_id', $renewed->id)->sole();

    expect($renewed->is($this->current))->toBeFalse()
        ->and($renewed->starts_on->toDateString())->toBe($this->current->ends_on->addDay()->toDateString())
        ->and($renewed->plan_id)->toBe($this->monthly->id)
        ->and($payment->amount->toDecimal())->toBe('2500.00')
        ->and($payment->received_by_staff_id)->toBe($this->desk->id);
});

it('renews without a payment when the amount is left empty, also from the members list', function () {
    Livewire::test(ListMembers::class)
        ->callAction(TestAction::make('renew')->table($this->member), ['amount' => null])
        ->assertHasNoActionErrors();

    $renewed = Membership::query()->whereBelongsTo($this->member)->latest('id')->firstOrFail();

    expect($renewed->is($this->current))->toBeFalse()
        ->and(Payment::query()->where('membership_id', $renewed->id)->exists())->toBeFalse();
});

it('needs a transaction number for a non-cash payment, and isn\'t offered when the last plan is gone', function () {
    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('renew', ['amount' => '2,500', 'method' => 'telebirr', 'reference' => ''])
        ->assertHasActionErrors(['reference' => 'required']);

    $this->monthly->delete();

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])->assertActionHidden('renew');
});

it('refuses a transaction number already recorded, and renews nothing', function () {
    Payment::receive($this->current, Money::of('100'), PaymentMethod::Telebirr, 'CJ12ABC34D', $this->branch, CarbonImmutable::parse('2026-11-29'), $this->desk);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction('renew', ['amount' => '2,500', 'method' => 'telebirr', 'reference' => 'cj12 abc34d'])
        ->assertHasActionErrors(['reference']);

    expect(Membership::query()->whereBelongsTo($this->member)->count())->toBe(1);
});
