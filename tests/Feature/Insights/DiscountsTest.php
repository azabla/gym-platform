<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\Insights;
use App\Filament\Staff\Widgets\Insights\DiscountsChart;
use App\Filament\Staff\Widgets\Insights\DiscountsTable;
use App\Filament\Staff\Widgets\Insights\TopDiscountsTable;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $newYear = PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR', 'discount' => '20%']);
    $student = DiscountGroup::factory()->for($this->gym)->create(['name' => 'Student', 'discount' => '10%']);

    $sell = fn (string $price, array $source, string $soldOn) => Membership::factory()
        ->for(Member::factory()->for($this->main, 'homeBranch')->create())
        ->create([
            'list_price' => Money::of('2,500'), 'price' => Money::of($price), 'discount_reason' => 'Discount',
            'promo_code_id' => $source['promo_code_id'] ?? null, 'discount_group_id' => $source['discount_group_id'] ?? null,
            'created_at' => CarbonImmutable::parse($soldOn, 'Africa/Addis_Ababa'),
        ]);

    $sell('2,000', ['promo_code_id' => $newYear->id], '2026-10-05 09:00');
    $sell('2,000', ['promo_code_id' => $newYear->id], '2026-11-05 09:00');
    $sell('2,250', ['discount_group_id' => $student->id], '2026-11-06 09:00');
    $sell('2,400', [], '2026-11-07 09:00');
});

it('gives the discounts insight and its CSV in the staff API to the roles that see money', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $this->getJson('/api/v1/organizations/demo-gym/insights/discounts?months=3')
        ->assertOk()
        ->assertJsonPath('data.months.1.month', '2026-10')
        ->assertJsonPath('data.months.2.amount.amount_minor', 85000)
        ->assertJsonPath('data.months.2.sales', 3)
        ->assertJsonPath('data.top.0.name', 'NEWYEAR')
        ->assertJsonPath('data.top.0.amount.amount_minor', 100000)
        ->assertJsonPath('data.top.1.name', 'Student');

    $csv = $this->get('/api/v1/organizations/demo-gym/reports/insights/discounts?months=3')->assertOk()->streamedContent();

    expect($csv)->toContain('Month,Given,Sales,"Promo codes","Discount groups",Typed,Memberships,Training,"Class passes"')
        ->toContain('2026-11,850.00,3,500.00,250.00,100.00,850.00,0.00,0.00');

    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson('/api/v1/organizations/demo-gym/insights/discounts')->assertForbidden();
});

it('shows the discounts month by month and the codes that gave the most in the panel', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    $this->get(Insights::getUrl())->assertOk();
    Livewire::test(DiscountsChart::class, ['pageFilters' => ['months' => 3]])->assertSee('Discounts by month');

    Livewire::test(DiscountsTable::class, ['pageFilters' => ['months' => 3]])
        ->assertSeeInOrder(['Nov 2026', '850.00 ETB', '3', '500.00 ETB', '250.00 ETB', '100.00 ETB']);

    Livewire::test(TopDiscountsTable::class, ['pageFilters' => ['months' => 3]])
        ->assertSeeInOrder(['NEWYEAR', 'Promo code', '1,000.00 ETB', '2', 'Student', 'Discount group', '250.00 ETB', '1']);
});
