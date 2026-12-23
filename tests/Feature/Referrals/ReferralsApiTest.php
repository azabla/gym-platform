<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->selam = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Selam Bekele']);
    $this->staffRoute = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->dawit = ['full_name' => 'Dawit Alemu', 'phone' => '0922 11 22 33'];
});

it('records who sent a lead by their code, and keeps them when the member is registered', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);

    $this->postJson(($this->staffRoute)('leads.store'), [...$this->dawit, 'source' => 'referral', 'referral_code' => strtolower((string) $this->hana->referral_code)])
        ->assertCreated()
        ->assertJsonPath('data.referred_by', ['id' => $this->hana->id, 'name' => 'Hana Girma']);

    // Hana was first, so another member can't be named now.
    $register = [...$this->dawit, 'home_branch_id' => $this->main->id];
    $this->postJson(($this->staffRoute)('members.store'), [...$register, 'referral_code' => $this->selam->referral_code])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['referral_code' => 'Hana Girma already sent them.']);
    expect(Member::query()->where('phone', '+251922112233')->exists())->toBeFalse();

    $this->postJson(($this->staffRoute)('members.store'), $register)
        ->assertCreated()
        ->assertJsonPath('data.referred_by.id', $this->hana->id)
        ->assertJsonPath('data.friends', ['sent' => 0, 'joined' => 0, 'rewarded' => 0]);

    $this->getJson(($this->staffRoute)('members.show', ['member' => $this->hana->id]))
        ->assertJsonPath('data.referral_code', $this->hana->referral_code)
        ->assertJsonPath('data.referred_by', null)
        ->assertJsonPath('data.friends', ['sent' => 1, 'joined' => 0, 'rewarded' => 0]);
    $this->getJson(($this->staffRoute)('members.index', ['search' => 'Dawit']))
        ->assertJsonPath('data.0.referred_by.name', 'Hana Girma')
        ->assertJsonMissingPath('data.0.friends');
});

it('records who sent a member afterwards, until their first plan, and gives the friend their code', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    ReferralTerms::of($this->gym)->set(null, '10%');
    $update = fn (Member $member, array $answers) => $this->patchJson(($this->staffRoute)('members.update', ['member' => $member->id]), $answers);

    $update($this->selam, ['referred_by_member_id' => $this->hana->id])->assertOk()->assertJsonPath('data.referred_by.id', $this->hana->id);
    expect(PromoCode::query()->sole()->member_id)->toBe($this->selam->id);

    // Two answers, nobody's code, another gym's member, themselves, and someone with a plan already.
    $update($this->hana, ['referral_code' => 'ABCDEF', 'referred_by_member_id' => $this->selam->id])->assertJsonValidationErrors('referral_code');
    $update($this->hana, ['referral_code' => 'ZZZZZZ'])->assertJsonValidationErrors(['referral_code' => 'No member has this invite code.']);
    $update($this->hana, ['referred_by_member_id' => 999999])->assertJsonValidationErrors('referred_by_member_id');
    $update($this->hana, ['referral_code' => $this->hana->referral_code])->assertJsonValidationErrors('referral_code');
    Membership::factory()->for($this->hana)->for(Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]))->create(['price' => Money::of('2,500')]);
    $update($this->hana, ['full_name' => 'Changed', 'referred_by_member_id' => $this->selam->id])->assertJsonValidationErrors('referred_by_member_id');
    expect($this->hana->refresh()->full_name)->toBe('Hana Girma');
});

it('lets owners set what each side gets, one at a time, without the language', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $settings = fn (array $answers) => $this->patchJson(($this->staffRoute)('settings.update'), $answers);

    $settings(['refer_a_friend' => ['reward' => '300', 'welcome' => '10%']])->assertOk()->assertJsonPath('data.refer_a_friend', ['on' => true, 'reward' => '300', 'welcome' => '10%']);
    $settings(['refer_a_friend' => ['welcome' => null]])->assertOk()->assertJsonPath('data.refer_a_friend', ['on' => true, 'reward' => '300', 'welcome' => null]);
    $settings(['refer_a_friend' => ['reward' => 'a lot']])->assertJsonValidationErrors('refer_a_friend.reward');
    $settings([])->assertJsonValidationErrors('message_language');

    expect(ReferralTerms::of($this->gym)->reward)->toBe('300');
});

it('gives owners and managers the friends sent as a CSV', function () {
    Referrals::recordFor($this->selam, $this->hana);

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson(($this->staffRoute)('reports.referrals'))->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Manager);
    $csv = $this->get(($this->staffRoute)('reports.referrals', ['from' => '2026-12-24', 'to' => '2026-12-24']))->assertOk()->assertDownload()->streamedContent();
    expect($csv)->toContain('Selam Bekele')->toContain('Hana Girma');
});
