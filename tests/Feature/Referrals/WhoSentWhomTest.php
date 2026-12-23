<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Staff\Resources\Members\Pages\CreateMember;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->today = $this->gym->today();
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->monthly = Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]);
    $this->phone = PhoneNumber::of('0922112233');
    $this->lead = fn (?Member $referrer): Lead => Lead::add('Dawit Alemu', $this->phone, LeadSource::Desk, $this->main, $this->owner, referredBy: $referrer);
});

it('gives every member a code of their own, found however it is typed, and none to an archived member', function () {
    $other = Member::factory()->for($this->main, 'homeBranch')->create();

    expect($this->hana->referral_code)->toMatch('/^[A-HJ-NP-Z2-9]{6}$/')
        ->and($other->referral_code)->not->toBe($this->hana->referral_code)
        ->and(Member::findByReferralCode(' '.strtolower(substr($this->hana->referral_code, 0, 3)).' '.substr($this->hana->referral_code, 3))?->id)->toBe($this->hana->id)
        ->and(Member::findByReferralCode(''))->toBeNull();

    $this->hana->delete();
    expect(Member::findByReferralCode($this->hana->referral_code))->toBeNull();
});

it('keeps the first member who sent a lead, and passes them on when the lead is registered', function () {
    $selam = Member::factory()->for($this->main, 'homeBranch')->create();

    ($this->lead)(null);
    $lead = ($this->lead)($this->hana);
    expect(($this->lead)($selam)->id)->toBe($lead->id)
        ->and($lead->refresh()->referred_by_member_id)->toBe($this->hana->id);

    $friend = $lead->register($this->owner, $this->main);
    expect($friend->referred_by_member_id)->toBe($this->hana->id)
        ->and($friend->referred_at)->not->toBeNull()
        ->and($this->hana->friendsSent()->sole()->id)->toBe($friend->id);
});

it('passes on who sent a lead when they are registered outside the lead, or buy a plan first', function () {
    ($this->lead)($this->hana);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(CreateMember::class)
        ->fillForm(['full_name' => 'Dawit Alemu', 'phone' => '0922112233', 'home_branch_id' => $this->main->id])
        ->call('create')
        ->assertHasNoFormErrors();
    expect(Member::query()->where('phone', '+251922112233')->sole()->referred_by_member_id)->toBe($this->hana->id);

    Lead::add('Sara Bekele', PhoneNumber::of('0922112244'), LeadSource::Desk, $this->main, $this->owner, referredBy: $this->hana);
    $sara = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922112244']);
    Membership::sell($sara, $this->monthly, $this->today, $this->owner);
    expect($sara->refresh()->referred_by_member_id)->toBe($this->hana->id);
});

it('refuses themselves, an archived member, a second member, and someone who already had a real plan', function () {
    $friend = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922112233']);
    $refusalOf = function (Closure $record): ?string {
        try {
            $record();
        } catch (ReferralRefused $refusal) {
            return $refusal->getMessage();
        }

        return null;
    };

    expect($refusalOf(fn () => Referrals::recordFor($friend, $friend)))->toBe('Someone can\'t be sent by themselves.');

    $gone = Member::factory()->for($this->main, 'homeBranch')->create();
    $gone->delete();
    expect($refusalOf(fn () => Referrals::recordFor($friend, $gone)))->toBe('The member who sent them is archived.');

    // A trial, a day pass, a free plan or a cancelled membership doesn't make them old.
    foreach ([1 => ['for_trials' => true, 'price' => Money::zero()], ['sold_to_walk_ins' => true, 'price' => Money::of('100')], ['price' => Money::zero()]] as $month => $plan) {
        Membership::factory()->for($friend)->for(Plan::factory()->for($this->gym)->create($plan))->create(['starts_on' => "2026-0{$month}-01", 'ends_on' => "2026-0{$month}-02"]);
    }
    Membership::factory()->for($friend)->for($this->monthly)->cancelled()->create();

    Referrals::recordFor($friend, $this->hana);
    Referrals::recordFor($friend, $this->hana);
    expect($friend->refresh()->referred_by_member_id)->toBe($this->hana->id)
        ->and($refusalOf(fn () => Referrals::recordFor($friend, Member::factory()->for($this->main, 'homeBranch')->create())))->toBe('Hana Girma already sent them.');

    $regular = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '0922112255']);
    Membership::factory()->for($regular)->for($this->monthly)->create(['starts_on' => '2026-01-01', 'ends_on' => '2026-01-31']);
    expect($refusalOf(fn () => Referrals::recordFor($regular, $this->hana)))->toStartWith('Only someone new')
        ->and($refusalOf(fn () => Lead::add('Regular', PhoneNumber::of('0922112255'), LeadSource::Desk, $this->main, $this->owner, referredBy: $this->hana)))->toStartWith('Only someone new');
});
