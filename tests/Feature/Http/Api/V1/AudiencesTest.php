<?php

declare(strict_types=1);

use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    foreach ([$this->main, $this->main, $this->bole] as $branch) {
        $member = Member::factory()->for($branch, 'homeBranch')->create();
        Membership::factory()->for($member)->for($plan)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-10-31']);
    }
    $this->url = fn (string $name = 'index', array $parameters = []) => route("api.v1.organizations.audiences.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('saves an audience and says how many it holds now, with its first members', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->postJson(($this->url)('store'), ['name' => 'To win back', 'rules' => ['to_win_back' => true]])
        ->assertCreated()
        ->assertJsonPath('data.name', 'To win back')
        ->assertJsonPath('data.rules', ['to_win_back' => true])
        ->assertJsonPath('data.members_count', 3)
        ->assertJsonCount(3, 'data.members');
});

it('refuses rules that narrow nothing, unknown filters and a branch not theirs', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->postJson(($this->url)('store'), ['name' => 'Everyone', 'rules' => ['owes' => false]])
        ->assertUnprocessable()->assertJsonValidationErrors(['rules' => 'Set at least one filter.']);
    $this->postJson(($this->url)('store'), ['name' => 'X', 'rules' => ['being_erased' => true]])
        ->assertUnprocessable()->assertJsonValidationErrors(['rules']);
    $this->postJson(($this->url)('store'), ['name' => 'X', 'rules' => ['home_branch_id' => $this->bole->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['rules.home_branch_id']);
});

it('counts for the staff member\'s branches, changes, archives and restores', function () {
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $audience = Audience::factory()->for($this->gym)->create(['created_by_staff_id' => $owner->id, 'name' => 'Lapsed']);
    $manager = actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson(($this->url)())->assertOk()->assertJsonPath('data.0.members_count', 2);
    $this->patchJson(($this->url)('update', ['audience' => $audience->id]), ['name' => 'Mine now'])->assertForbidden();

    $mine = Audience::factory()->for($this->gym)->create(['created_by_staff_id' => $manager->id, 'name' => 'Mine']);
    $this->patchJson(($this->url)('update', ['audience' => $mine->id]), ['rules' => ['home_branch_id' => $this->main->id, 'to_win_back' => true]])
        ->assertOk()
        ->assertJsonPath('data.members_count', 2);
    $this->postJson(($this->url)('archive', ['audience' => $mine->id]))->assertOk()->assertJsonPath('data.archived', true);
    $this->getJson(($this->url)('index', ['archived' => 1]))->assertOk()->assertJsonCount(1, 'data');
    $this->postJson(($this->url)('restore', ['audience' => $mine->id]))->assertOk()->assertJsonPath('data.archived', false);
});

it('keeps audiences from receptionists', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->getJson(($this->url)())->assertForbidden();
    $this->postJson(($this->url)('store'), ['name' => 'X', 'rules' => ['to_win_back' => true]])->assertForbidden();
});
