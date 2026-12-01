<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Insights\OfferResults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $atMain = Member::factory()->count(3)->for($this->main, 'homeBranch')->create();
    $atBole = Member::factory()->for($this->bole, 'homeBranch')->create();

    // "Win back", 4 codes: one used on a membership (2,500 for 2,000, paid in full, a 300 refund),
    // one on training sold at Bole (6,000 for 4,800, 1,000 paid).
    $given = PromoCode::giveToEach([...$atMain->all(), $atBole], 'Win back', '20%', $this->owner, CarbonImmutable::parse('2026-12-01'))['given'];
    $winBackMembership = Membership::factory()->for($atMain[0])->create(['list_price' => Money::of('2,500'), 'price' => Money::of('2,000'), 'discount_reason' => 'Promo code', 'promo_code_id' => $given[0]->id]);
    Payment::factory()->for($winBackMembership)->create(['amount' => Money::of('2,000'), 'branch_id' => $this->main->id]);
    Payment::factory()->for($winBackMembership)->refund()->create(['amount' => Money::of('300'), 'branch_id' => $this->main->id]);
    $pack = TrainingPack::factory()->for($atBole)->create(['branch_id' => $this->bole->id, 'list_price' => Money::of('6,000'), 'price' => Money::of('4,800'), 'discount_reason' => 'Promo code', 'promo_code_id' => $given[3]->id]);
    Payment::receive($pack, Money::of('1,000'), PaymentMethod::Cash, null, $this->bole, $this->gym->today(), $this->owner);

    // NEWYEAR, shared: one membership (2,500 for 2,250), 1,000 paid, a voided payment and money brought in left out.
    $newYear = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '10%', 'created_at' => CarbonImmutable::parse('2026-11-10 09:00', 'Africa/Addis_Ababa')]);
    $newYearMembership = Membership::factory()->for(Member::factory()->for($this->main, 'homeBranch')->create())
        ->create(['list_price' => Money::of('2,500'), 'price' => Money::of('2,250'), 'discount_reason' => 'Promo code', 'promo_code_id' => $newYear->id]);
    Payment::factory()->for($newYearMembership)->create(['amount' => Money::of('1,000'), 'branch_id' => $this->main->id]);
    Payment::factory()->for($newYearMembership)->voided()->create(['amount' => Money::of('500'), 'branch_id' => $this->main->id]);
    Payment::factory()->for($newYearMembership)->broughtIn()->create(['amount' => Money::of('400'), 'branch_id' => $this->main->id]);

    // A code for one member, unused; and a code made before the months chosen.
    PromoCode::giveTo($atMain[1], '500', $this->owner, CarbonImmutable::parse('2026-12-05'));
    PromoCode::factory()->for($this->gym)->create(['code' => 'OLD', 'created_at' => CarbonImmutable::parse('2026-06-01')]);
});

it('gives each offer and code made in the months chosen its uptake and money, newest first', function () {
    $rows = app(OfferResults::class)->of($this->gym, 3, null);

    expect(array_column($rows, 'name'))->toBe(['Given to one member', 'Win back', 'NEWYEAR'])
        ->and($rows[1])->toEqual([
            'kind' => 'offer', 'name' => 'Win back', 'made_on' => '2026-12-20', 'given' => 4, 'codes_used' => 2, 'used' => 2,
            'discount' => Money::of('1,700'), 'sold_for' => Money::of('6,800'), 'taken' => Money::of('2,700'),
        ])
        ->and($rows[2])->toEqual([
            'kind' => 'code', 'name' => 'NEWYEAR', 'made_on' => '2026-11-10', 'given' => null, 'codes_used' => 1, 'used' => 1,
            'discount' => Money::of('250'), 'sold_for' => Money::of('2,250'), 'taken' => Money::of('1,000'),
        ])
        ->and($rows[0]['given'])->toBe(1)
        ->and($rows[0]['used'])->toBe(0);
});

it('counts only a branch\'s sales and the codes given to its members', function () {
    $atMain = collect(app(OfferResults::class)->of($this->gym, 3, [$this->main->id]))->keyBy('name');

    expect($atMain['Win back']['given'])->toBe(3)
        ->and($atMain['Win back']['used'])->toBe(1)
        ->and($atMain['Win back']['taken'])->toEqual(Money::of('1,700'));
});
