<?php

declare(strict_types=1);

use App\Dashboards\DiscountsGiven;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $main = Branch::factory()->for($this->gym)->create();
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $members = Member::factory()->count(3)->for($main, 'homeBranch')->create();
    $newYear = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '10%']);
    $this->offer = PromoCode::giveToEach($members, 'Win back December', '20%', $owner, CarbonImmutable::parse('2026-12-01'))['given'];

    $sell = fn (Member $member, PromoCode $code, string $price) => Membership::factory()->for($member)->create([
        'list_price' => Money::of('2,500'), 'price' => Money::of($price), 'discount_reason' => 'Promo code', 'promo_code_id' => $code->id,
        'created_at' => CarbonImmutable::parse('2026-12-10 09:00', 'Africa/Addis_Ababa'),
    ]);

    // Two of the offer's codes used, 500 off each; NEWYEAR used once, 250 off.
    $sell($members[0], $this->offer[0], '2,000');
    $sell($members[1], $this->offer[1], '2,000');
    $sell(Member::factory()->for($main, 'homeBranch')->create(), $newYear, '2,250');
});

it('counts an offer\'s codes together under its name in the codes that gave the most', function () {
    $top = app(DiscountsGiven::class)->top($this->gym, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'), null);

    expect($top)->toEqual([
        ['source' => 'offer', 'name' => 'Win back December', 'amount' => Money::of('1,000'), 'sales' => 2],
        ['source' => 'promo_code', 'name' => 'NEWYEAR', 'amount' => Money::of('250'), 'sales' => 1],
    ]);
});

it('shows a code\'s offer beside it in the Discounts CSV', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $csv = $this->get(route('api.v1.organizations.reports.discounts', ['organization' => 'demo-gym', 'from' => '2026-12-01', 'to' => '2026-12-31']))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain("{$this->offer[0]->code} (Win back December)")
        ->toContain(',NEWYEAR,');
});
