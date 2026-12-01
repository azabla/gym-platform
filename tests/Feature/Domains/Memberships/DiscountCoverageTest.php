<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\MemberDiscount;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->today = CarbonImmutable::parse('2026-12-01');
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->member = Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch')->create();
    $this->plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,000')]);
    $this->package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000')]);
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['name' => '10 classes', 'price' => Money::of('1,000')]);
    $this->training = new Sale(SaleKind::Training, $this->package->id, $this->package->name, $this->package->price);
    $this->classes = new Sale(SaleKind::ClassPass, $this->passType->id, $this->passType->name, $this->passType->price);
});

it('keeps a code to plans until it is told to cover training or passes, all or chosen', function () {
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '20%']);

    expect($code->refusalToUse($this->member, $this->plan, $this->today))->toBeNull()
        ->and($code->refusalToUse($this->member, $this->training, $this->today)?->getMessage())->toBe('This promo code isn\'t for 10 sessions training.')
        ->and($code->refusalToUse($this->member, $this->classes, $this->today)?->getMessage())->toBe('This promo code isn\'t for the 10 classes class pass.');

    $code->coverTraining(Coverage::All);
    $other = ClassPassType::factory()->for($this->gym)->create();
    $code->coverClassPasses(Coverage::Chosen, [$other->id]);
    $code->forceFill(['covers_plans' => false])->save();

    expect($code->refresh()->priceIfFor($this->training))->toEqual(Money::of('4,800'))
        ->and($code->priceIfFor($this->classes))->toBeNull()
        ->and($code->priceIfFor($this->plan))->toBeNull()
        ->and($code->classPassTypeIds())->toBe([$other->id]);

    $code->coverClassPasses(Coverage::Chosen, [$this->passType->id]);

    expect($code->refresh()->priceIfFor($this->classes))->toEqual(Money::of('800'));
});

it('counts uses, and once per member, across memberships, training and passes', function () {
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'CLASSES', 'discount' => '100', 'max_uses' => 2]);
    $code->coverClassPasses(Coverage::All);
    $pass = ClassPass::factory()->for($this->member)->ofType($this->passType)->create();
    $pass->forceFill(['promo_code_id' => $code->id, 'price' => Money::of('900'), 'discount_reason' => 'Promo code CLASSES'])->save();

    expect($code->usesCount())->toBe(1)
        ->and(PromoCode::query()->withUsesCount()->findOrFail($code->id)->usesCount())->toBe(1)
        ->and($code->refusalToUse($this->member, $this->classes, $this->today)?->getMessage())->toBe('This promo code can be used once per member, and this member has used it.');
});

it('gives a group\'s price only on what the group applies to, and the lower price wins', function () {
    $student = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Student', 'discount' => '10%']);
    MemberDiscount::assign($this->member, $student, null, Staff::factory()->for($this->gym)->owner()->create());

    expect(Pricing::bestFor($this->member, $this->plan, $this->today)->price)->toEqual(Money::of('1,800'))
        ->and(Pricing::bestFor($this->member, $this->training, $this->today)->isDiscounted())->toBeFalse();

    $student->update(['applies_to_training' => true, 'applies_to_memberships' => false]);

    expect(Pricing::bestFor($this->member, $this->training, $this->today)->price)->toEqual(Money::of('5,400'))
        ->and(Pricing::bestFor($this->member, $this->training, $this->today)->discountGroup?->is($student))->toBeTrue()
        ->and(Pricing::bestFor($this->member, $this->plan, $this->today)->isDiscounted())->toBeFalse();

    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'PT25', 'discount' => '25%']);
    $code->coverTraining(Coverage::All);

    expect(Pricing::bestFor($this->member, $this->training, $this->today, $code->refresh())->promoCode?->is($code))->toBeTrue()
        ->and(Pricing::bestFor($this->member, $this->training, $this->today, $code)->price)->toEqual(Money::of('4,500'));
});
