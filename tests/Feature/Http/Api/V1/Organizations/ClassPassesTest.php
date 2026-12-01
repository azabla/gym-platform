<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->yoga = ClassType::factory()->for($this->gym)->create(['name' => 'Yoga']);
    $this->passType = ClassPassType::factory()->for($this->gym)->create(['name' => '10 classes', 'price' => Money::of('1,500'), 'classes_count' => 10]);
});

it('sells a class pass, takes payment for it, then cancels and refunds it in the staff app', function () {
    actingAsStaff($this->gym, StaffRole::Manager);
    $yogaOnly = ClassPassType::factory()->for($this->gym)->dropIn()->create(['name' => 'Yoga drop-in']);
    $yogaOnly->coverOnly($this->yoga);
    $yogaOnly->makeAvailableOnlyAt($this->bole);

    $this->getJson('/api/v1/organizations/demo-gym/class-pass-types?branch_id='.$this->main->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', '10 classes')
        ->assertJsonPath('data.0.covers_every_class', true);

    $this->getJson('/api/v1/organizations/demo-gym/class-pass-types')
        ->assertJsonPath('data.0.class_types', [['id' => $this->yoga->id, 'name' => 'Yoga']])
        ->assertJsonPath('data.0.branch_ids', [$this->bole->id]);

    $id = $this->postJson('/api/v1/organizations/demo-gym/class-passes', [
        'member_id' => $this->member->id,
        'class_pass_type_id' => $this->passType->id,
        'branch_id' => $this->main->id,
    ])
        ->assertCreated()
        ->assertJsonPath('data.starts_on', '2026-12-01')
        ->assertJsonPath('data.classes.left_to_book', 10)
        ->assertJsonPath('data.balance_due.amount_minor', 150000)
        ->json('data.id');

    $this->postJson("/api/v1/organizations/demo-gym/class-passes/{$id}/payments", ['amount' => '1,500', 'method' => PaymentMethod::Cash->value, 'branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.class_pass.name', '10 classes')
        ->assertJsonPath('data.membership', null);

    $this->getJson("/api/v1/organizations/demo-gym/class-passes?member_id={$this->member->id}&status=active")
        ->assertOk()
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.balance_due.amount_minor', 0);

    $this->postJson("/api/v1/organizations/demo-gym/class-passes/{$id}/refunds", ['amount' => '1,500', 'method' => PaymentMethod::Cash->value, 'branch_id' => $this->main->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['class_pass']);

    $this->postJson("/api/v1/organizations/demo-gym/class-passes/{$id}/cancel", ['reason' => 'Moved away'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled.reason', 'Moved away');

    $this->postJson("/api/v1/organizations/demo-gym/class-passes/{$id}/refunds", ['amount' => '1,500', 'method' => PaymentMethod::Cash->value, 'branch_id' => $this->main->id])
        ->assertCreated();
});

it('refuses a pass not sold at the branch, and keeps passes to the staff member\'s branches', function () {
    $this->passType->makeAvailableOnlyAt($this->bole);
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson('/api/v1/organizations/demo-gym/class-passes', ['member_id' => $this->member->id, 'class_pass_type_id' => $this->passType->id, 'branch_id' => $this->main->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['class_pass_type_id' => 'This class pass isn\'t sold at this branch.']);

    $atBole = ClassPass::factory()->ofType($this->passType)->create(['member_id' => Member::factory()->for($this->bole, 'homeBranch'), 'branch_id' => $this->bole->id]);

    $this->getJson("/api/v1/organizations/demo-gym/class-passes/{$atBole->id}")->assertForbidden();
    $this->postJson("/api/v1/organizations/demo-gym/class-passes/{$atBole->id}/cancel", ['reason' => 'x'])->assertForbidden();
});

it('shows trainers no class passes', function () {
    actingAsStaff($this->gym, StaffRole::Trainer);

    $this->getJson('/api/v1/organizations/demo-gym/class-passes')->assertForbidden();
});

it('sells a pass with a promo code through the staff API', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist);
    $code = PromoCode::factory()->for($this->gym)->create(['code' => 'CLASS20', 'discount' => '20%']);

    $sale = ['member_id' => $this->member->id, 'class_pass_type_id' => $this->passType->id, 'branch_id' => $this->main->id, 'promo_code' => 'CLASS20'];

    $this->postJson('/api/v1/organizations/demo-gym/class-passes', $sale)
        ->assertJsonValidationErrors(['promo_code' => 'This promo code isn\'t for the 10 classes class pass.']);

    $code->coverClassPasses(Coverage::All);

    $this->postJson('/api/v1/organizations/demo-gym/class-passes', $sale)
        ->assertCreated()
        ->assertJsonPath('data.price.amount_minor', 120000)
        ->assertJsonPath('data.list_price.amount_minor', 150000)
        ->assertJsonPath('data.discount_reason', 'Promo code CLASS20');
});
