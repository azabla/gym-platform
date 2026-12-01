<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\MemberDiscount;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\CreatePaymentLinkAction;
use App\Filament\Staff\Actions\RefundAction;
use App\Filament\Staff\Actions\SellClassPassAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Resources\ClassBookings\Pages\ListClassBookings;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use App\Filament\Staff\Resources\ClassPasses\Pages\ListClassPasses;
use App\Filament\Staff\Resources\ClassPasses\Pages\ViewClassPass;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\PaymentLinks\Pages\ListPaymentLinks;
use App\Filament\Staff\Resources\Payments\Pages\ListPayments;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['name' => '10 classes', 'price' => Money::of('1,500'), 'classes_count' => 10, 'valid_days' => 60]);
});

it('sells a class pass from the member\'s page from today, then takes the payment', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->mountAction(SellClassPassAction::class)
        ->assertSchemaStateSet(['branch_id' => $this->main->id])
        ->fillForm(['class_pass_type_id' => $this->passType->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $pass = ClassPass::query()->sole();

    expect($pass->member_id)->toBe($this->member->id)
        ->and($pass->classes_count)->toBe(10)
        ->and($pass->starts_on->toDateString())->toBe('2026-12-01')
        ->and($pass->ends_on->toDateString())->toBe('2027-01-29')
        ->and(ActivityRecord::query()->where('action', ActivityAction::ClassPassSold)->count())->toBe(1);

    Livewire::test(ViewClassPass::class, ['record' => $pass->getRouteKey()])
        ->assertSee(['Hana Girma', '10 classes'])
        ->mountAction(TakePaymentAction::class)
        ->assertSchemaStateSet(['amount' => '1500.00'])
        ->fillForm(['amount' => '1,500', 'method' => PaymentMethod::Cash->value])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertActionHidden(RefundAction::class)
        ->assertActionHidden('cancel');

    $payment = Payment::query()->sole();

    expect($payment->class_pass_id)->toBe($pass->id)
        ->and($payment->member_id)->toBe($this->member->id)
        ->and($payment->paidForName())->toBe('10 classes')
        ->and(Payment::balanceOf($pass)->balanceDue->isZero())->toBeTrue();

    Livewire::test(ListPayments::class)
        ->filterTable('paid_for', 'class_pass')
        ->assertCanSeeTableRecords([$payment])
        ->filterTable('paid_for', 'training')
        ->assertCanNotSeeTableRecords([$payment]);
});

it('refuses a pass not sold at the branch', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->passType->makeAvailableOnlyAt($this->bole);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction(SellClassPassAction::class, ['branch_id' => $this->main->id, 'class_pass_type_id' => $this->passType->id])
        ->assertHasActionErrors(['class_pass_type_id']);

    expect(ClassPass::query()->count())->toBe(0)
        ->and(ClassPass::refusalToSell($this->member, $this->passType, $this->main)?->getMessage())->toBe('This class pass isn\'t sold at this branch.');
});

it('lets owners and managers cancel a pass, then refund it, and counts what it owes', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $pass = ClassPass::factory()->for($this->member)->ofType($this->passType)->create();
    Payment::receive($pass, Money::of('1,000'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-01'), $owner);

    expect(Payment::balancesDueOf([$this->member->id])[$this->member->id] ?? null)->toEqual(Money::of('500'));

    Livewire::test(ViewClassPass::class, ['record' => $pass->getRouteKey()])
        ->callAction('cancel', ['reason' => 'Moved away'])
        ->assertHasNoActionErrors()
        ->mountAction(RefundAction::class)
        ->assertSchemaStateSet(['amount' => '1000.00'])
        ->fillForm(['method' => PaymentMethod::Cash->value, 'branch_id' => $this->main->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($pass->refresh()->cancel_reason)->toBe('Moved away')
        ->and(Payment::balanceOf($pass)->amountPaid->isZero())->toBeTrue()
        ->and(Payment::balancesDueOf([$this->member->id]))->not->toHaveKey($this->member->id)
        ->and(ActivityRecord::query()->where('action', ActivityAction::ClassPassCancelled)->count())->toBe(1);
});

it('shows staff limited to a branch only the passes sold there, filtered by status; trainers see none', function () {
    $atMain = ClassPass::factory()->for($this->member)->ofType($this->passType)->create();
    $boleMember = Member::factory()->for($this->bole, 'homeBranch')->create();
    $atBole = ClassPass::factory()->for($boleMember)->ofType($this->passType)->create();
    $expired = ClassPass::factory()->for($this->member)->ofType($this->passType)->create(['starts_on' => '2026-09-01', 'ends_on' => '2026-10-30']);
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ListClassPasses::class)
        ->assertCanSeeTableRecords([$atMain, $expired])
        ->assertCanNotSeeTableRecords([$atBole])
        ->filterTable('status', 'expired')
        ->assertCanSeeTableRecords([$expired])
        ->assertCanNotSeeTableRecords([$atMain]);

    actingAsStaffInPanel($this->gym, StaffRole::Trainer);

    $this->get(ClassPassResource::getUrl('index', ['tenant' => $this->gym]))->assertForbidden();
});

it('shows which places were booked with a pass, and filters them', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $pass = ClassPass::factory()->for($this->member)->ofType($this->passType)->create();
    $boxing = ClassType::factory()->for($this->gym)->create(['name' => 'Boxing']);
    $groupClass = GroupClass::factory()->for($boxing, 'classType')->create(['branch_id' => $this->main->id, 'starts_at' => CarbonImmutable::parse('2026-12-02 18:00', 'Africa/Addis_Ababa')->utc()]);
    $withPass = $groupClass->book($this->member, null, CarbonImmutable::now());

    expect($withPass->class_pass_id)->toBe($pass->id);

    Livewire::test(ListClassBookings::class)
        ->assertSee('10 classes')
        ->filterTable('booked_with', 'class_pass')
        ->assertCanSeeTableRecords([$withPass])
        ->filterTable('booked_with', 'plan')
        ->assertCanNotSeeTableRecords([$withPass]);
});

it('creates a Chapa payment link for what is owed on a pass', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ChapaAccount::factory()->for($this->gym)->create();
    fakeChapaCheckout();
    $pass = ClassPass::factory()->for($this->member)->ofType($this->passType)->create();

    Livewire::test(ViewClassPass::class, ['record' => $pass->getRouteKey()])
        ->callAction(CreatePaymentLinkAction::class, ['amount' => '1,500', 'branch_id' => $this->main->id])
        ->assertHasNoActionErrors();

    $link = PaymentLink::query()->sole();

    expect($link->class_pass_id)->toBe($pass->id)
        ->and($link->description())->toBe('10 classes class pass');

    Livewire::test(ListPaymentLinks::class)
        ->filterTable('for', 'class_pass')
        ->assertCanSeeTableRecords([$link])
        ->filterTable('for', 'training')
        ->assertCanNotSeeTableRecords([$link]);
});

it('sells a pass at a group\'s price when the group applies to class passes, or a code\'s when lower', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $student = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Student', 'discount' => '10%', 'applies_to_class_passes' => true]);
    MemberDiscount::assign($this->member, $student, null, Staff::factory()->for($this->gym)->owner()->create());
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'CLASS20', 'discount' => '20%']);
    $code->coverClassPasses(Coverage::Chosen, [$this->passType->id]);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction(SellClassPassAction::class, ['branch_id' => $this->main->id, 'class_pass_type_id' => $this->passType->id])
        ->assertHasNoActionErrors();

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction(SellClassPassAction::class, ['branch_id' => $this->main->id, 'class_pass_type_id' => $this->passType->id, 'promo_code' => 'CLASS20'])
        ->assertHasNoActionErrors();

    [$withGroup, $withCode] = ClassPass::query()->orderBy('id')->get()->all();

    expect($withGroup->price)->toEqual(Money::of('1,350'))
        ->and($withGroup->discount_group_id)->toBe($student->id)
        ->and($withCode->price)->toEqual(Money::of('1,200'))
        ->and($withCode->promo_code_id)->toBe($code->id)
        ->and($withCode->list_price)->toEqual(Money::of('1,500'));
});

it('filters the class passes running low or ending soon, for the desk to follow up', function () {
    $plenty = ClassPass::factory()->for($this->member)->ofType($this->passType)->create();
    $low = ClassPass::factory()->for($this->member)->ofType($this->passType)->create(['classes_count' => 1]);
    $ending = ClassPass::factory()->for($this->member)->ofType($this->passType)->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-12-06']);
    $expired = ClassPass::factory()->for($this->member)->ofType($this->passType)->create(['classes_count' => 1, 'starts_on' => '2026-10-01', 'ends_on' => '2026-11-30']);
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ListClassPasses::class)
        ->filterTable('running_low')
        ->assertCanSeeTableRecords([$low, $ending])
        ->assertCanNotSeeTableRecords([$plenty, $expired]);
});
