<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\Dashboard;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\Plans\Pages\EditPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->desk = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->branch);
    $this->dayPass = Plan::factory()->for($this->gym)->create(['name' => 'Day Pass', 'price' => Money::of('200'), 'duration_count' => 1, 'duration_unit' => DurationUnit::Day, 'sold_to_walk_ins' => true]);
});

it('registers a walk-in, sells the pass for today, takes the payment and lets them in', function () {
    Livewire::test(Dashboard::class)
        ->callAction('walkIn', ['full_name' => 'Abel Tesfaye', 'phone' => '0911 55 66 77', 'branch_id' => $this->branch->id, 'plan_id' => $this->dayPass->id, 'amount' => '200', 'method' => 'cash'])
        ->assertHasNoActionErrors()
        ->assertNotified('Abel Tesfaye has a Day Pass and is let in.');

    $member = Member::query()->where('phone', '+251911556677')->sole();
    $membership = Membership::query()->whereBelongsTo($member)->sole();

    expect($member->home_branch_id)->toBe($this->branch->id)
        ->and($membership->starts_on->toDateString())->toBe('2026-11-29')
        ->and(Payment::query()->where('membership_id', $membership->id)->sole()->amount->toDecimal())->toBe('200.00')
        ->and(CheckIn::query()->where('member_id', $member->id)->sole()->reason_code)->toBeNull();
});

it('uses the member already registered with the phone instead of adding another', function () {
    $hana = Member::factory()->for($this->branch, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);

    Livewire::test(ListMembers::class)
        ->callAction('walkIn', ['full_name' => 'Hana G', 'phone' => '0911223344', 'branch_id' => $this->branch->id, 'plan_id' => $this->dayPass->id, 'amount' => '200', 'method' => 'cash'])
        ->assertHasNoActionErrors();

    expect(Member::query()->count())->toBe(1)
        ->and(Membership::query()->whereBelongsTo($hana)->count())->toBe(1);
});

it('is offered only once a plan is sold to walk-ins, which owners set on the plan', function () {
    $this->dayPass->update(['sold_to_walk_ins' => false]);

    Livewire::test(Dashboard::class)->assertActionHidden('walkIn');

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(EditPlan::class, ['record' => $this->dayPass->getRouteKey()])
        ->fillForm(['sold_to_walk_ins' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->dayPass->refresh()->sold_to_walk_ins)->toBeTrue();
});

it('refuses a transaction number already recorded, and sells nothing', function () {
    $sell = fn (string $phone, string $reference) => Livewire::test(Dashboard::class)
        ->callAction('walkIn', ['full_name' => 'Abel Tesfaye', 'phone' => $phone, 'branch_id' => $this->branch->id, 'plan_id' => $this->dayPass->id, 'amount' => '200', 'method' => 'telebirr', 'reference' => $reference]);

    $sell('0911556677', 'CJ12ABC34D')->assertHasNoActionErrors();
    $sell('0911556688', 'cj12 abc34d')->assertHasActionErrors(['reference']);

    expect(Payment::query()->count())->toBe(1)
        ->and(Member::query()->count())->toBe(1);
});
