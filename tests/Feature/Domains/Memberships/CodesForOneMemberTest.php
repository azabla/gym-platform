<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Pricing\Pricing;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->today = CarbonImmutable::parse('2026-12-01');
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $main = Branch::factory()->for($this->gym)->create();
    $this->hana = Member::factory()->for($main, 'homeBranch')->create();
    $this->abebe = Member::factory()->for($main, 'homeBranch')->create();
    $this->manager = Staff::factory()->for($this->gym)->create();
    $this->plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,000')]);
    $package = TrainingPackage::factory()->for($this->gym)->create(['name' => '10 sessions', 'price' => Money::of('6,000')]);
    $this->training = new Sale(SaleKind::Training, $package->id, $package->name, $package->price);
});

it('gives a member a made-up code for one use, by them only, ending in 30 days and covering everything', function () {
    $code = PromoCode::giveTo($this->hana, '20%', $this->manager, $this->today, note: 'Sorry about the broken shower');

    expect($code->code)->toMatch('/^GIFT-[A-HJ-NP-Z2-9]{6}$/')
        ->and($code->member_id)->toBe($this->hana->id)
        ->and($code->max_uses)->toBe(1)
        ->and($code->starts_on->toDateString())->toBe('2026-12-01')
        ->and($code->ends_on->toDateString())->toBe('2026-12-31')
        ->and($code->covers_plans)->toBeTrue()
        ->and($code->training_cover)->toBe(Coverage::All)
        ->and($code->class_passes_cover)->toBe(Coverage::All)
        ->and($code->note)->toBe('Sorry about the broken shower')
        ->and($code->created_by_staff_id)->toBe($this->manager->id)
        ->and(Pricing::bestFor($this->hana, $this->training, $this->today, $code)->price)->toEqual(Money::of('4,800'));
});

it('refuses the code to anyone but the member, and once they have used it', function () {
    $code = PromoCode::giveTo($this->hana, '500', $this->manager, $this->today, endsOn: CarbonImmutable::parse('2026-12-10'), training: Coverage::None);

    expect($code->refusalToUse($this->abebe, $this->plan, $this->today)?->getMessage())->toBe('This promo code is for another member.')
        ->and($code->refusalToUse($this->hana, $this->plan, $this->today))->toBeNull()
        ->and($code->refusalToUse($this->hana, $this->training, $this->today)?->getMessage())->toBe('This promo code isn\'t for 10 sessions training.')
        ->and($code->refusalToUse($this->hana, $this->plan, CarbonImmutable::parse('2026-12-11'))?->getMessage())->toBe('This promo code ended on 10 December 2026.');

    Membership::factory()->for($this->hana)->for($this->plan)->create([
        'list_price' => Money::of('2,000'), 'price' => Money::of('1,500'), 'discount_reason' => 'Promo code', 'promo_code_id' => $code->id,
    ]);

    expect($code->refresh()->refusalToUse($this->hana, $this->plan, $this->today)?->getMessage())->toBe('This promo code has been used up.');
});

it('won\'t give a code with a discount it can\'t read', function () {
    PromoCode::giveTo($this->hana, 'lots', $this->manager, $this->today);
})->throws(InvalidDiscount::class);
