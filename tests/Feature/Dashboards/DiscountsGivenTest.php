<?php

declare(strict_types=1);

use App\Dashboards\DiscountsGiven;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00:00', 'Africa/Addis_Ababa'));

    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $monthly = Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]);
    $this->newYear = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '20%']);
    $this->student = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Student', 'discount' => '10%']);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->abebe = Member::factory()->for($this->bole, 'homeBranch')->create();

    $source = fn (array $source): array => [
        'discount_reason' => array_key_exists('reason', $source) ? $source['reason'] : 'Discount',
        'promo_code_id' => $source['promo_code_id'] ?? null,
        'discount_group_id' => $source['discount_group_id'] ?? null,
    ];
    $this->membership = fn (Branch $home, string $price, array $from, string $soldOn) => Membership::factory()->for(Member::factory()->for($home, 'homeBranch')->create())->for($monthly)->create([
        'list_price' => Money::of('2,500'), 'price' => Money::of($price), ...$source($from),
        'created_at' => CarbonImmutable::parse($soldOn, 'Africa/Addis_Ababa'),
    ]);

    // December: 500 off with NEWYEAR and 250 for a Student at Main; 300 typed at Bole.
    ($this->membership)($this->main, '2,000', ['promo_code_id' => $this->newYear->id], '2026-12-10 09:00');
    ($this->membership)($this->main, '2,250', ['discount_group_id' => $this->student->id], '2026-12-11 09:00');
    ($this->membership)($this->bole, '2,200', ['reason' => 'Loyal member'], '2026-12-12 09:00');
    // Training sold at Bole with NEWYEAR, 1,200 off; a class pass sold at Main for a Student, 150 off.
    TrainingPack::factory()->for($this->hana)->create([
        'branch_id' => $this->bole->id, 'list_price' => Money::of('6,000'), 'price' => Money::of('4,800'),
        ...$source(['promo_code_id' => $this->newYear->id]), 'created_at' => CarbonImmutable::parse('2026-12-15 09:00', 'Africa/Addis_Ababa'),
    ]);
    ClassPass::factory()->for($this->abebe)->create([
        'branch_id' => $this->main->id, 'list_price' => Money::of('1,500'), 'price' => Money::of('1,350'),
        ...$source(['discount_group_id' => $this->student->id]), 'created_at' => CarbonImmutable::parse('2026-12-16 09:00', 'Africa/Addis_Ababa'),
    ]);
    // November, at 00:30 on the 1st of December where the gym is (still the 30th in UTC): December's.
    ($this->membership)($this->main, '2,400', ['reason' => 'Late start'], '2026-12-01 00:30');
    ($this->membership)($this->main, '2,000', ['promo_code_id' => $this->newYear->id], '2026-11-20 09:00');
    // Sold at list price: no discount.
    ($this->membership)($this->main, '2,500', ['reason' => null], '2026-12-12 09:00');
});

it('adds up what came off in the period, by source and by what was sold', function () {
    $given = app(DiscountsGiven::class)->between($this->gym, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), null);

    expect($given['amount'])->toEqual(Money::of('2,500'))
        ->and($given['sales'])->toBe(6)
        ->and($given['by_source'])->toEqual(['promo_code' => Money::of('1,700'), 'discount_group' => Money::of('400'), 'typed' => Money::of('400')])
        ->and($given['by_kind'])->toEqual(['membership' => Money::of('1,150'), 'training' => Money::of('1,200'), 'class_pass' => Money::of('150')]);
});

it('counts memberships at the member\'s home branch and training and passes where they were sold', function () {
    $atMain = app(DiscountsGiven::class)->between($this->gym, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), [$this->main->id]);

    // The three memberships of members at Main (500, 250, 100) and the pass sold there (150); not the training sold at Bole.
    expect($atMain['amount'])->toEqual(Money::of('1,000'))
        ->and($atMain['sales'])->toBe(4);
});

it('gives each month\'s discounts and the codes and groups that gave the most', function () {
    $discountsGiven = app(DiscountsGiven::class);
    $months = [CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-12-01')];

    $byMonth = $discountsGiven->byMonth($this->gym, $months, null);

    expect(array_column($byMonth, 'month'))->toBe(['2026-11', '2026-12'])
        ->and($byMonth[0]['amount'])->toEqual(Money::of('500'))
        ->and($byMonth[1]['amount'])->toEqual(Money::of('2,500'));

    expect($discountsGiven->top($this->gym, $months[0], CarbonImmutable::parse('2026-12-31'), null))->toEqual([
        ['source' => 'promo_code', 'name' => 'NEWYEAR', 'amount' => Money::of('2,200'), 'sales' => 3],
        ['source' => 'discount_group', 'name' => 'Student', 'amount' => Money::of('400'), 'sales' => 2],
    ]);
});
