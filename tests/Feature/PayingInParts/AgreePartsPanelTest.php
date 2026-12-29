<?php

declare(strict_types=1);

use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Actions\AgreePartsAction;
use App\Filament\Staff\Actions\CheckInAction;
use App\Filament\Staff\Actions\CreatePaymentLinkAction;
use App\Filament\Staff\Actions\EndAgreementAction;
use App\Filament\Staff\Actions\RenewMembershipAction;
use App\Filament\Staff\Actions\SellClassPassAction;
use App\Filament\Staff\Actions\SellMembershipAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\ClassPasses\Pages\ViewClassPass;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Staff\Resources\TrainingPacks\Pages\ViewTrainingPack;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create());
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->hana = Member::factory()->for($this->bole, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('1000')]);
    $this->monthly = fn (): Membership => Membership::factory()->create(['member_id' => $this->hana->id, 'plan_id' => $this->plan->id]);
});

function onTheSalesPage(Membership $membership): Testable
{
    return Livewire::test(ViewMembership::class, ['record' => $membership->getRouteKey()]);
}

/**
 * The parts running for the sale: ['2026-12-10 500.00', …].
 *
 * @return list<string>
 */
function partsRunningFor(Membership|TrainingPack|ClassPass $sale): array
{
    return PaymentAgreement::runningFor($sale)?->parts->map(fn ($part): string => $part->due_on->toDateString().' '.$part->amount->toDecimal())->all() ?? [];
}

it('fills in equal parts to agree, which the desk can change', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    $membership = ($this->monthly)();

    onTheSalesPage($membership)
        ->mountAction(AgreePartsAction::class)
        ->assertMountedActionModalSee(['You can agree 3 parts at most, the last within 30 days.', 'The parts add up to what is owed.'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Agreed: 2 parts.');

    expect(partsRunningFor($membership))->toBe(['2026-12-10 500.00', '2027-01-09 500.00']);

    onTheSalesPage($membership)
        ->assertSee('Paid in parts')
        ->assertSee('10 Dec 2026')
        ->mountAction(AgreePartsAction::class)
        ->fillForm(['count' => 3])
        ->callMountedAction()
        ->assertNotified('Agreed: 3 parts.');

    expect(partsRunningFor($membership))->toBe(['2026-12-10 334.00', '2026-12-25 333.00', '2027-01-09 333.00']);

    onTheSalesPage($membership)
        ->callAction(AgreePartsAction::class, ['note' => 'Pays after payday', 'parts' => [
            ['due_on' => '2026-12-10', 'amount' => '400'],
            ['due_on' => '2026-12-31', 'amount' => '500'],
        ]])
        ->assertNotified('The parts add up to 900.00 ETB, but 1,000.00 ETB is owed.');

    onTheSalesPage($membership)
        ->callAction(AgreePartsAction::class, ['note' => 'Pays after payday', 'parts' => [
            ['due_on' => '2026-12-10', 'amount' => '400'],
            ['due_on' => '2026-12-31', 'amount' => '600'],
        ]]);

    expect(partsRunningFor($membership))->toBe(['2026-12-10 400.00', '2026-12-31 600.00'])
        ->and(PaymentAgreement::runningFor($membership)->note)->toBe('Pays after payday');
});

it('opens agreeing on the sale\'s page when it is sold with the switch on', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);

    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->callAction(SellMembershipAction::class, ['plan_id' => $this->plan->id, 'starts_on' => '2026-12-10', 'in_parts' => true])
        ->assertHasNoFormErrors()
        ->assertRedirect(MembershipResource::getUrl('view', ['record' => Membership::query()->sole(), 'action' => 'agreeParts']));

    $passType = ClassPassType::factory()->for($this->gym)->create();
    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->callAction(SellClassPassAction::class, ['branch_id' => $this->bole->id, 'class_pass_type_id' => $passType->id])
        ->assertHasNoFormErrors()
        ->assertRedirect(ClassPassResource::getUrl('view', ['record' => ClassPass::query()->sole()]));
});

it('renews with part paid now and the rest in parts', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    Membership::factory()->create(['member_id' => $this->hana->id, 'plan_id' => $this->plan->id, 'starts_on' => '2026-11-11', 'ends_on' => '2026-12-10']);

    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->callAction(RenewMembershipAction::class, ['amount' => '400', 'method' => PaymentMethod::Cash->value, 'branch_id' => $this->bole->id, 'in_parts' => true])
        ->assertHasNoFormErrors()
        ->assertRedirect(MembershipResource::getUrl('view', ['record' => Membership::query()->latest('id')->firstOrFail(), 'action' => 'agreeParts']));

    $renewed = Membership::query()->latest('id')->firstOrFail();
    onTheSalesPage($renewed)->callAction(AgreePartsAction::class);

    // The rest in one part, on the last day the limits give.
    expect(partsRunningFor($renewed))->toBe(['2027-01-09 600.00']);
});

it('suggests what is due now when taking a payment or sending a link', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    $membership = ($this->monthly)();
    PaymentAgreement::factory()->about($membership)->withParts(['2026-12-10' => '400', '2026-12-20' => '600'])->create();

    onTheSalesPage($membership)
        ->mountAction(CreatePaymentLinkAction::class)
        ->assertSchemaStateSet(['amount' => '400.00']);

    onTheSalesPage($membership)
        ->mountAction(TakePaymentAction::class)
        ->assertMountedActionModalSee('Due now, as agreed: 400.00 ETB.')
        ->assertSchemaStateSet(['amount' => '400.00'])
        ->fillForm(['method' => PaymentMethod::Cash->value])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    onTheSalesPage($membership)
        ->mountAction(TakePaymentAction::class)
        ->assertSchemaStateSet(['amount' => '600.00']);
});

it('lets only owners and managers end what was agreed, or agree again once a part is late', function () {
    $membership = ($this->monthly)();
    PaymentAgreement::factory()->about($membership)->withParts(['2026-12-05' => '400', '2026-12-20' => '600'])->create(['agreed_on' => '2026-12-05']);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    onTheSalesPage($membership)
        ->assertActionHidden(EndAgreementAction::class)
        ->callAction(AgreePartsAction::class)
        ->assertNotified('A part is late, so only an owner or manager can agree new dates.');

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);
    onTheSalesPage($membership)
        ->callAction(EndAgreementAction::class, ['reason' => 'Paying at the end of the year'])
        ->assertHasNoFormErrors()
        ->assertNotified('Agreement ended.');

    expect(PaymentAgreement::runningFor($membership))->toBeNull();
    onTheSalesPage($membership)->assertDontSee('Paid in parts')->assertActionHidden(EndAgreementAction::class);
});

it('hides parts from trainers, accountants can\'t agree them, and nothing is offered once paid', function () {
    $pack = TrainingPack::factory()->create(['member_id' => $this->hana->id]);
    PaymentAgreement::factory()->about($pack)->withParts(['2026-12-10' => '3000', '2026-12-20' => '3000'])->create();
    $pass = ClassPass::factory()->create(['member_id' => $this->hana->id]);

    $trainer = actingAsStaffInPanel($this->gym, StaffRole::Trainer, $this->bole);
    $pack->forceFill(['trainer_staff_id' => $trainer->id])->save();
    Livewire::test(ViewTrainingPack::class, ['record' => $pack->getRouteKey()])
        ->assertDontSee('Paid in parts')
        ->assertActionHidden(AgreePartsAction::class);

    actingAsStaffInPanel($this->gym, StaffRole::Accountant, $this->bole);
    Livewire::test(ViewTrainingPack::class, ['record' => $pack->getRouteKey()])
        ->assertSee('Paid in parts')
        ->assertActionHidden(AgreePartsAction::class);

    $receptionist = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    Livewire::test(ViewClassPass::class, ['record' => $pass->getRouteKey()])->assertActionVisible(AgreePartsAction::class);
    Payment::receive($pass, $pass->price, PaymentMethod::Cash, null, $this->bole, $this->gym->today(), $receptionist);
    Livewire::test(ViewClassPass::class, ['record' => $pass->getRouteKey()])->assertActionHidden(AgreePartsAction::class);
});

it('lets owners set how far receptionists may go', function () {
    $membership = ($this->monthly)();
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(GymSettings::class)
        ->assertSee('3 parts')
        ->callAction(TestAction::make('changeAgreementLimits')->schemaComponent('pay-in-parts'), ['most_parts' => 0, 'most_days' => 30])
        ->assertHasNoActionErrors()
        ->assertNotified('Limits for paying in parts saved.');
    Livewire::test(GymSettings::class)->assertSee('No parts: owners and managers only');

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    onTheSalesPage($membership)->assertActionHidden(AgreePartsAction::class);
    Livewire::test(GymSettings::class)->assertActionDoesNotExist(TestAction::make('changeAgreementLimits')->schemaComponent('pay-in-parts'));

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->bole);
    onTheSalesPage($membership)->assertActionVisible(AgreePartsAction::class);
    expect(AgreementLimits::of($this->gym)->most_parts)->toBe(0);
});

it('lets a late member in and tells the desk, but not a trainer', function () {
    $membership = ($this->monthly)();
    PaymentAgreement::factory()->about($membership)->withParts(['2026-12-05' => '400', '2026-12-20' => '600'])->create(['agreed_on' => '2026-12-05']);
    $checkIn = fn () => Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])->callAction(CheckInAction::class, ['branch_id' => $this->bole->id]);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->bole);
    $checkIn()->assertNotified(Notification::make()->warning()->persistent()->title('Hana Girma is let in.')->body('<p>Late with 400.00 ETB for Monthly, due 5 Dec 2026.</p>'));

    $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'Africa/Addis_Ababa'));
    actingAsStaffInPanel($this->gym, StaffRole::Trainer, $this->bole);
    $checkIn()->assertNotified(Notification::make()->success()->title('Hana Girma is let in.'));

    expect(CheckIn::query()->whereNull('reason_code')->count())->toBe(2);
});
