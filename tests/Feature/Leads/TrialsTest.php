<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Exceptions\LeadRefused;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->today = $this->gym->today();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist, 'works_at_all_branches' => false]);
    $this->receptionist->assignToBranches($this->main);
    $this->trial = Plan::factory()->for($this->gym)->forTrials()->create();
    $this->monthly = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,500')]);
    $this->lead = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, null, $this->receptionist, email: 'dawit@example.com');
});

it('registers the lead and gives them a free trial from today, then marks them joined when they buy a plan', function () {
    $trial = $this->lead->startTrial($this->receptionist, $this->main, $this->trial);
    $member = Member::query()->sole();

    expect($member->full_name)->toBe('Dawit Alemu')
        ->and($member->getAttribute('phone'))->toBe('+251922112233')
        ->and($member->email)->toBe('dawit@example.com')
        ->and($member->home_branch_id)->toBe($this->main->id)
        ->and($trial->price->isZero())->toBeTrue()
        ->and($trial->starts_on->toDateString())->toBe('2026-12-24')
        ->and($trial->ends_on->toDateString())->toBe('2026-12-24')
        ->and($this->lead->refresh()->status)->toBe(LeadStatus::Trial)
        ->and($this->lead->member_id)->toBe($member->id)
        ->and($this->lead->branch_id)->toBe($this->main->id)
        ->and($this->lead->notes()->latest('id')->first()?->body)->toBe('Trial day at Main.');

    Membership::sell($member, $this->monthly, $this->today->addDay(), $this->receptionist);

    expect($this->lead->refresh()->status)->toBe(LeadStatus::Joined)
        ->and($this->lead->joined_at)->not->toBeNull()
        ->and($this->lead->notes()->latest('id')->first()?->kind)->toBe(LeadNoteKind::Joined);
});

it('marks a lead joined when a member with their phone buys in the app, even after the lead was lost', function () {
    $this->lead->lose('Said no.', $this->receptionist);
    $member = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '+251922112233']);

    Membership::buyInApp($member, $this->monthly, $this->today, Money::of('2,500'));

    expect($this->lead->refresh()->status)->toBe(LeadStatus::Joined)
        ->and($this->lead->member_id)->toBe($member->id)
        ->and($this->lead->lost_at)->toBeNull();
});

it('doesn\'t count a membership brought in by an import as joining', function () {
    $member = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '+251922112233']);

    Membership::bringIn($member, $this->monthly, $this->today->subMonths(2), $this->today->subMonth(), $this->receptionist);

    expect($this->lead->refresh()->status)->toBe(LeadStatus::New);
});

it('keeps plans for trials off sale and always free', function () {
    $member = Member::factory()->for($this->main, 'homeBranch')->create();

    expect(Plan::query()->onSaleAt($this->main->id)->pluck('id')->all())->toBe([$this->monthly->id])
        ->and(Membership::refusalToSell($member, $this->trial, $this->today, $this->today))->toBeInstanceOf(MembershipRefused::class)
        ->and(fn () => Plan::factory()->for($this->gym)->forTrials()->create(['price' => Money::of('100')]))->toThrow(QueryException::class);
});

it('refuses a trial the rules refuse', function (Closure $act, string $field) {
    expect(fn () => $act->call($this))->toThrow(function (LeadRefused $refusal) use ($field) {
        expect($refusal->field)->toBe($field);
    });
})->with([
    'a second trial for the phone' => [function () {
        $this->lead->startTrial($this->receptionist, $this->main, $this->trial);
        $this->lead->refresh()->lose('Didn\'t come back.', $this->receptionist);
        $this->lead->reopen($this->receptionist);
        Membership::query()->update(['ends_on' => $this->today->subDay()->toDateString(), 'starts_on' => $this->today->subDay()->toDateString()]);
        $this->lead->refresh()->startTrial($this->receptionist, $this->main, $this->trial);
    }, 'lead'],
    'a plan that isn\'t for trials' => [fn () => $this->lead->startTrial($this->receptionist, $this->main, $this->monthly), 'plan_id'],
    'a trial plan not valid at the branch' => [function () {
        $this->trial->forceFill(['available_at_all_branches' => false])->save();
        $this->trial->branches()->sync([$this->bole->id => ['organization_id' => $this->gym->id]]);
        $this->lead->startTrial(Staff::factory()->for($this->gym)->owner()->create(), $this->main, $this->trial);
    }, 'plan_id'],
    'a branch they don\'t work at' => [fn () => $this->lead->startTrial($this->receptionist, $this->bole, $this->trial), 'branch_id'],
    'a member with a membership now' => [function () {
        $member = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => '+251922112233']);
        Membership::bringIn($member, $this->monthly, $this->today->subDays(3), null, $this->receptionist);
        $this->lead->startTrial($this->receptionist, $this->main, $this->trial);
    }, 'phone'],
    'a lost lead' => [function () {
        $this->lead->lose('No.', $this->receptionist);
        $this->lead->startTrial($this->receptionist, $this->main, $this->trial);
    }, 'lead'],
]);
