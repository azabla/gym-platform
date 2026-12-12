<?php

declare(strict_types=1);

use App\Audiences\AudienceMembers;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Enums\Gender;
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
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);

    $this->lapsedAtMain = Member::factory()->for($this->main, 'homeBranch')->create(['gender' => Gender::Female]);
    Membership::factory()->for($this->lapsedAtMain)->for($plan)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-10-31']);
    $this->lapsedAtBole = Member::factory()->for($this->bole, 'homeBranch')->create(['gender' => Gender::Male]);
    Membership::factory()->for($this->lapsedAtBole)->for($plan)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-10-31']);
    $this->active = Member::factory()->for($this->main, 'homeBranch')->create(['gender' => Gender::Female]);
    Membership::factory()->for($this->active)->for($plan)->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
});

function idsOf($query): array
{
    return $query->orderBy('id')->pluck('id')->all();
}

it('finds the members its rules find, worked out now', function () {
    $toWinBackAtMain = new AudienceRules(homeBranchId: $this->main->id, toWinBack: true);

    expect(idsOf(AudienceMembers::matching($toWinBackAtMain, $this->owner)))->toBe([$this->lapsedAtMain->id])
        ->and(idsOf(AudienceMembers::matching(new AudienceRules(membershipToday: 'active'), $this->owner)))->toBe([$this->active->id])
        ->and(idsOf(AudienceMembers::matching(new AudienceRules(gender: 'female'), $this->owner)))->toBe([$this->lapsedAtMain->id, $this->active->id]);

    $this->travelTo(CarbonImmutable::parse('2027-02-15 10:00', 'Africa/Addis_Ababa'));

    expect(idsOf(AudienceMembers::matching($toWinBackAtMain, $this->owner)))->toBe([$this->active->id], 'December\'s member has lapsed since, October\'s is past 90 days');
});

it('reaches only the members at the staff member\'s branches', function () {
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $manager->assignToBranches($this->bole);
    $audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));

    expect(idsOf(AudienceMembers::of($audience, $this->owner)))->toBe([$this->lapsedAtMain->id, $this->lapsedAtBole->id])
        ->and(idsOf(AudienceMembers::of($audience, $manager)))->toBe([$this->lapsedAtBole->id])
        ->and(AudienceMembers::countsOf([$audience], $manager))->toBe([$audience->id => 1]);
});

it('keeps its rules as the list does, and needs at least one', function () {
    $rules = AudienceRules::fromArray(['home_branch_id' => (string) $this->main->id, 'to_win_back' => '1', 'owes' => false, 'gender' => '']);

    expect($rules->toArray())->toBe(['home_branch_id' => $this->main->id, 'to_win_back' => true])
        ->and(fn () => Audience::named($this->owner, 'Everyone', new AudienceRules))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AudienceRules(membershipToday: 'soon'))->toThrow(InvalidArgumentException::class);
});
