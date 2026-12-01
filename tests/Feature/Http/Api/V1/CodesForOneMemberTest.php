<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->tigist = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Tigist Haile']);
    $this->abebe = Member::factory()->for($this->main, 'homeBranch')->create();
    Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,000')]);
    $this->give = fn (Member $member, array $body = []) => test()->postJson(
        route('api.v1.organizations.members.promo-codes.store', ['organization' => 'demo-gym', 'member' => $member->id]),
        ['discount' => '20%', ...$body],
    );
});

it('lets an owner give a member a code of their own through the staff API, and lists whose it is', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $response = ($this->give)($this->tigist, ['ends_on' => '2026-12-15', 'covers_class_passes' => false, 'note' => 'Win back'])
        ->assertCreated()
        ->assertJsonPath('data.member', ['id' => $this->tigist->id, 'name' => 'Tigist Haile'])
        ->assertJsonPath('data.note', 'Win back')
        ->assertJsonPath('data.max_uses', 1)
        ->assertJsonPath('data.ends_on', '2026-12-15')
        ->assertJsonPath('data.training_cover', 'all')
        ->assertJsonPath('data.class_passes_cover', 'none');

    expect($response->json('data.code'))->toStartWith('GIFT-');
    PromoCode::factory()->for($this->gym)->create(['code' => 'NEWYEAR']);

    $this->getJson(route('api.v1.organizations.promo-codes.index', ['organization' => 'demo-gym', 'for_member' => $this->tigist->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.member.id', $this->tigist->id);
});

it('refuses a code from receptionists and managers elsewhere, and one that covers nothing', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    ($this->give)($this->tigist)->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Manager, $this->bole);
    ($this->give)($this->tigist)->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    ($this->give)($this->tigist, ['covers_plans' => false, 'covers_training' => false, 'covers_class_passes' => false])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['covers_plans']);
    ($this->give)($this->tigist, ['discount' => 'lots'])->assertUnprocessable()->assertJsonValidationErrors(['discount']);
});

it('lists the member\'s own codes in the app, and refuses them to anyone else', function () {
    $owner = actingAsStaff($this->gym, StaffRole::Owner);
    actingAsOrganization($this->gym);
    $forTigist = PromoCode::giveTo($this->tigist, '500', $owner, CarbonImmutable::parse('2026-12-01'), training: Coverage::None);
    PromoCode::giveTo($this->tigist, '10%', $owner, CarbonImmutable::parse('2026-11-01'), endsOn: CarbonImmutable::parse('2026-11-20'));
    PromoCode::giveTo($this->abebe, '20%', $owner, CarbonImmutable::parse('2026-12-01'));

    actingAsMember($this->tigist);

    $this->getJson(route('api.v1.me.gyms.promo-codes.index', ['organization' => 'demo-gym']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.code', $forTigist->code)
        ->assertJsonPath('data.0.discount', '500')
        ->assertJsonPath('data.0.ends_on', '2026-12-31')
        ->assertJsonPath('data.0.training_cover', 'none');

    actingAsMember($this->abebe);

    $this->getJson(route('api.v1.me.gyms.plans.index', ['organization' => 'demo-gym', 'promo_code' => $forTigist->code]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.promo_code.0', 'This promo code is for another member.');
});
