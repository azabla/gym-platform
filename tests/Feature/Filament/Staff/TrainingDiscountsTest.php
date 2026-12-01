<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\Payment;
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
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Actions\SellTrainingAction;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Support\ActivityText;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000')]);
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->sell = fn (array $data) => Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->callAction(SellTrainingAction::class, ['branch_id' => $this->main->id, 'starts_on' => '2026-12-01', 'training_package_id' => $this->package->id, 'trainer_staff_id' => $this->trainer->id, ...$data]);
});

it('sells training at a promo code\'s price for the desk, logging the list price and code', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'PT25', 'discount' => '25%']);
    $code->coverTraining(Coverage::All);

    ($this->sell)(['promo_code' => 'pt25'])->assertHasNoActionErrors();

    $pack = TrainingPack::query()->sole();

    expect($pack->price)->toEqual(Money::of('4,500'))
        ->and($pack->list_price)->toEqual(Money::of('6,000'))
        ->and($pack->discount_reason)->toBe('Promo code PT25')
        ->and($pack->promo_code_id)->toBe($code->id)
        ->and(Payment::balanceOf($pack)->balanceDue)->toEqual(Money::of('4,500'))
        ->and($code->refresh()->usesCount())->toBe(1);

    $record = ActivityRecord::query()->where('action', ActivityAction::TrainingPackSold)->sole();

    expect(ActivityText::of($record))->toContain('(list price 6,000.00 ETB; Promo code PT25)');
});

it('refuses a code that doesn\'t cover training, and gives the member\'s group price when the group applies to training', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '20%']);

    ($this->sell)(['promo_code' => 'NEWYEAR'])->assertHasActionErrors(['promo_code']);

    $student = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Student', 'discount' => '10%', 'applies_to_training' => true]);
    MemberDiscount::assign($this->member, $student, null, Staff::factory()->for($this->gym)->owner()->create());

    ($this->sell)([])->assertHasNoActionErrors();

    $pack = TrainingPack::query()->sole();

    expect($pack->price)->toEqual(Money::of('5,400'))
        ->and($pack->discount_group_id)->toBe($student->id)
        ->and($pack->discount_reason)->toBe('Discount group Student');
});

it('lets owners and managers type a discount, but not the desk', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    ($this->sell)(['discount' => '1,000', 'discount_reason' => 'Loyal member'])->assertHasNoActionErrors();

    expect(TrainingPack::query()->sole()->price)->toEqual(Money::of('5,000'))
        ->and(TrainingPack::query()->sole()->discount_reason)->toBe('Loyal member');

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ViewMember::class, ['record' => $this->member->getRouteKey()])
        ->mountAction(SellTrainingAction::class)
        ->assertSchemaComponentHidden('discount', 'mountedActionSchema0');
});
