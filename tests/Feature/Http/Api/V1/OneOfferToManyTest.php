<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->atMain = Member::factory()->count(2)->for($this->main, 'homeBranch')->create();
    $this->atBole = Member::factory()->for($this->bole, 'homeBranch')->create();
    $this->elsewhere = Member::factory()->create();
    $this->offer = fn (array $body) => test()->postJson(route('api.v1.organizations.promo-code-offers.store', ['organization' => 'demo-gym']), $body);
});

it('gives each member sent their own code under the offer, skipping those a manager can\'t reach or of another gym', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    ($this->offer)([
        'offer' => 'Win back December',
        'discount' => '20%',
        'member_ids' => [...$this->atMain->pluck('id')->all(), $this->atBole->id, $this->elsewhere->id],
    ])
        ->assertCreated()
        ->assertJsonPath('given', 2)
        ->assertJsonPath('skipped', 2)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.offer', 'Win back December')
        ->assertJsonPath('data.0.max_uses', 1);

    $this->getJson(route('api.v1.organizations.promo-codes.index', ['organization' => 'demo-gym', 'offer' => 'Win back December']))
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('needs the offer\'s name and at most 500 members, and keeps it from receptionists', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    ($this->offer)(['discount' => '20%', 'member_ids' => range(1, 501)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['offer', 'member_ids']);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    ($this->offer)(['offer' => 'X', 'discount' => '20%', 'member_ids' => [$this->atMain[0]->id]])->assertForbidden();
    expect(PromoCode::query()->acrossOrganizations()->count())->toBe(0);
});
