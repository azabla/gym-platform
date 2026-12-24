<?php

declare(strict_types=1);

use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\ChangePlanAction;
use App\Filament\Staff\Actions\RefundAction;
use App\Filament\Staff\Actions\VoidPaymentAction;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\Memberships\Pages\ListMemberships;
use App\Filament\Staff\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Staff\Resources\Payments\Pages\ViewPayment;
use App\Reports\MembershipsReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    // With 12 of Monthly's 30 days left, paid in full.
    $this->travelTo(CarbonImmutable::parse('2026-03-19 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->hana = Member::factory()->for($this->bole, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->seller = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $plan = fn (string $name, string $price, int $days): Plan => Plan::factory()->for($this->gym)->create(['name' => $name, 'price' => Money::of($price), 'duration_count' => $days, 'duration_unit' => DurationUnit::Day]);
    $this->monthlyPlan = $plan('Monthly', '2,500', 30);
    $this->threeMonths = $plan('3 Months', '6,500', 90);
    $this->dayPass = $plan('Day pass', '300', 1);
    $this->monthly = Membership::sell($this->hana, $this->monthlyPlan, CarbonImmutable::parse('2026-03-01'), $this->seller);
    Payment::receive($this->monthly, Money::of('2,500'), PaymentMethod::Telebirr, 'CJ12ABC34D', $this->bole, $this->gym->today(), $this->seller);
    $this->page = fn (?Membership $membership = null): Testable => Livewire::test(ViewMembership::class, ['record' => ($membership ?? $this->monthly)->getRouteKey()]);
    $this->changed = fn (): ?Membership => $this->monthly->refresh()->changedTo;
});

it('shows what the change comes to, and takes what is left to pay at once', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    $yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $yoga->includeOnlyIn($this->monthlyPlan);
    GroupClass::factory()->for($yoga, 'classType')->create(['branch_id' => $this->bole->id, 'starts_at' => CarbonImmutable::parse('2026-03-21 18:00', 'Africa/Addis_Ababa')->utc()])
        ->book($this->hana, null, CarbonImmutable::now());

    ($this->page)()
        ->mountAction(ChangePlanAction::class)
        ->fillForm(['plan_id' => $this->threeMonths->id])
        ->assertSchemaStateSet(['amount' => '5500.00'])
        ->assertMountedActionModalSee([
            'Unused: 12 of 30 days, worth 1,000.00 ETB.',
            '3 Months from 19 Mar 2026 to 16 Jun 2026: 6,500.00 ETB, less 1,000.00 ETB already paid.',
            'To pay: 5,500.00 ETB.',
            'Not in the new plan, so their place is cancelled: Yoga, 21 Mar 2026 18:00.',
        ])
        ->fillForm(['amount' => '2,000', 'method' => PaymentMethod::Cash->value])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Changed to 3 Months, until 16 June 2026.')
        ->assertRedirect(MembershipResource::getUrl('view', ['record' => ($this->changed)()]));

    expect(Payment::balanceOf(($this->changed)())->balanceDue)->toEqual(Money::of('3,500'));
});

it('opens Agree parts next when the rest is to be paid in parts', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);

    ($this->page)()
        ->callAction(ChangePlanAction::class, ['plan_id' => $this->threeMonths->id, 'amount' => null, 'in_parts' => true])
        ->assertRedirect(MembershipResource::getUrl('view', ['record' => ($this->changed)(), 'action' => 'agreeParts']));
});

it('leaves a change with money to give back to an owner or manager, who refunds it next', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);

    ($this->page)()
        ->mountAction(ChangePlanAction::class)
        ->fillForm(['plan_id' => $this->dayPass->id])
        ->assertMountedActionModalSee(['To give back: 700.00 ETB.', 'An owner or manager has to make this change'])
        ->callMountedAction()
        ->assertNotified('This change leaves 700.00 ETB to give back, so an owner or manager has to make it.');

    expect(($this->changed)())->toBeNull();

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);

    ($this->page)()
        ->callAction(ChangePlanAction::class, ['plan_id' => $this->dayPass->id])
        ->assertRedirect(MembershipResource::getUrl('view', ['record' => $this->monthly, 'action' => 'refund']));

    ($this->page)()
        ->assertSee('Left to give back')
        ->mountAction(RefundAction::class)
        ->assertSchemaStateSet(['amount' => '700.00'])
        ->fillForm(['method' => PaymentMethod::Cash->value])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    ($this->page)()->assertActionHidden(RefundAction::class)->assertDontSee('Left to give back');
});

it('changes the plan a member is on from their page, at a discount a manager types', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);

    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->mountAction(ChangePlanAction::class)
        ->fillForm(['plan_id' => $this->threeMonths->id, 'discount' => '500', 'discount_reason' => 'A loyal member'])
        ->assertSchemaStateSet(['amount' => '5000.00'])
        ->fillForm(['amount' => null])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect(($this->changed)()->price)->toEqual(Money::of('6,000'))
        ->and(($this->changed)()->discount_reason)->toBe('A loyal member')
        ->and(Payment::balanceOf(($this->changed)())->balanceDue)->toEqual(Money::of('5,000'));
});

it('changes nothing when the payment can\'t be taken', function (array $payment, ?string $field) {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);

    $page = ($this->page)()->callAction(ChangePlanAction::class, ['plan_id' => $this->threeMonths->id, ...$payment]);

    $field === null ? $page->assertNotified('Only 5,500.00 ETB is still due on this membership.') : $page->assertHasFormErrors([$field]);
    expect(($this->changed)())->toBeNull();
})->with([
    'more than is left to pay' => [['amount' => '5,501', 'method' => 'cash'], null],
    'a transaction number already recorded' => [['amount' => '5,500', 'method' => 'telebirr', 'reference' => 'cj12 abc34d'], 'reference'],
]);

it('is offered only to staff who sell, on a membership that isn\'t over', function (StaffRole $role, bool $offered) {
    actingAsStaffInPanel($this->gym, $role, $this->bole);
    $page = ($this->page)();

    $offered ? $page->assertActionVisible(ChangePlanAction::class) : $page->assertActionHidden(ChangePlanAction::class);

    $this->travelTo(CarbonImmutable::parse('2026-04-01 10:00', 'Africa/Addis_Ababa'));
    ($this->page)()->assertActionHidden(ChangePlanAction::class);
})->with([
    'a receptionist' => [StaffRole::Receptionist, true],
    'an accountant' => [StaffRole::Accountant, false],
    'a trainer' => [StaffRole::Trainer, false],
]);

it('shows both memberships of a change, filters them and puts them in the CSV', function () {
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);
    $new = PlanChange::make($this->monthly, $this->dayPass, PriceChoice::full($this->dayPass->price), $manager, $this->gym->today());
    $moved = Payment::query()->where('method', PaymentMethod::PlanChange)->firstOrFail();

    ($this->page)()->assertSee('Changed to')->assertSee('Day pass, from 19 Mar 2026')->assertDontSee('Changed from');
    ($this->page)($new)->assertSee('Changed from')->assertSee('Monthly, from 1 Mar 2026');
    Livewire::test(ViewPayment::class, ['record' => $moved->getRouteKey()])->assertSee('Moved between plans')->assertActionHidden(VoidPaymentAction::class);

    Livewire::test(ListMemberships::class)->assertCanSeeTableRecords([$this->monthly, $new])
        ->filterTable('changed', 'to')->assertCanSeeTableRecords([$this->monthly])->assertCanNotSeeTableRecords([$new])
        ->filterTable('changed', 'from')->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$this->monthly])
        ->filterTable('changed', 'refund')->assertCanSeeTableRecords([$this->monthly])->assertCanNotSeeTableRecords([$new]);

    $report = new MembershipsReport(new ReportPeriod($this->gym, $this->gym->today(), $this->gym->today()));
    expect(array_slice($report->headings(), -3))->toBe(['Changed to', 'Unused value', 'Left to refund'])
        ->and(array_map(fn (array $row): array => array_slice($row, -3), iterator_to_array($report->rows(), false)))->toBe([['Day pass', '1000.00', '700.00'], ['', '', '']]);
});
