<?php

declare(strict_types=1);

use App\Domains\Imports\Enums\MemberImportRowOutcome;
use App\Domains\Imports\Exceptions\FileRefused;
use App\Domains\Imports\MemberImporter;
use App\Domains\Imports\Models\MemberImport;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\DurationUnit;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Admin\Resources\Gyms\Pages\ListGyms;
use App\Filament\Staff\Pages\Dashboard;
use App\Filament\Staff\Resources\Branches\Pages\ListBranches;
use App\Filament\Staff\Resources\Members\Pages\CreateMember;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\Staff\Pages\ListStaff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * How many members, branches and staff a gym's platform plan allows
 * (ADR 0081): at the limit nobody new is added, and members still renew.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main Branch']);
    $this->monthly = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,500'), 'duration_count' => 1, 'duration_unit' => DurationUnit::Month]);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->join = function (string $startsOn = '2026-12-01', string $endsOn = '2026-12-31'): Member {
        $member = Member::factory()->for($this->main, 'homeBranch')->create();
        Membership::factory()->for($member)->for($this->monthly)->create(['starts_on' => $startsOn, 'ends_on' => $endsOn, 'sold_by_staff_id' => $this->owner->id]);

        return $member;
    };
    $this->allow = fn (int ...$limits) => GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including(Feature::cases(), $limits)->create()));
    $this->url = '/api/v1/organizations/demo-gym';
});

it('registers nobody new at the limit, in the panel or the API, but still renews', function () {
    ($this->join)();
    $lapsed = ($this->join)('2026-10-01', '2026-10-31');
    ($this->allow)(members: 1);
    $refusal = 'The gym\'s platform plan allows 1 member with a running membership. No more can be added. An owner can ask for a bigger plan.';
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListMembers::class)->assertSee($refusal)->assertActionDisabled('create');
    Livewire::test(CreateMember::class)
        ->assertSee($refusal)
        ->fillForm(['full_name' => 'Dawit Alemu', 'phone' => '0922112233', 'home_branch_id' => $this->main->id])
        ->call('create')
        ->assertNotified($refusal);

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->postJson("{$this->url}/members", ['full_name' => 'Dawit Alemu', 'phone' => '0922112233', 'home_branch_id' => $this->main->id])
        ->assertForbidden()
        ->assertExactJson(['message' => $refusal, 'code' => 'PACKAGE_LIMIT']);
    expect(Member::query()->count())->toBe(2);

    $this->postJson("{$this->url}/members/{$lapsed->id}/memberships", ['plan_id' => $this->monthly->id, 'branch_id' => $this->main->id])->assertCreated();
});

it('has room again once a membership ends', function () {
    ($this->join)('2026-11-05', '2026-12-04');
    ($this->allow)(members: 1);
    actingAsStaff($this->gym, StaffRole::Receptionist);
    $register = fn () => $this->postJson("{$this->url}/members", ['full_name' => 'Dawit Alemu', 'phone' => '0922112233', 'home_branch_id' => $this->main->id]);

    $register()->assertForbidden();
    $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'Africa/Addis_Ababa'));
    $register()->assertCreated();
});

it('lets in a walk-in who was a member before at the limit, and nobody new', function () {
    Plan::factory()->for($this->gym)->create(['name' => 'Day pass', 'price' => Money::of('100'), 'sold_to_walk_ins' => true, 'duration_count' => 1, 'duration_unit' => DurationUnit::Day]);
    $dayPass = Plan::query()->where('name', 'Day pass')->sole();
    ($this->join)();
    $lapsed = ($this->join)('2026-10-01', '2026-10-31');
    ($this->allow)(members: 1);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $walkIn = fn (string $phone) => Livewire::test(ListMembers::class)
        ->callAction('walkIn', ['full_name' => 'Dawit Alemu', 'phone' => $phone, 'branch_id' => $this->main->id, 'plan_id' => $dayPass->id, 'amount' => '100', 'method' => 'cash']);

    $walkIn('0922112233')->assertNotified('The gym\'s platform plan allows 1 member with a running membership. No more can be added. An owner can ask for a bigger plan.');
    expect(Member::query()->count())->toBe(2);

    $walkIn($lapsed->phone);
    expect(Membership::query()->whereBelongsTo($lapsed)->count())->toBe(2);
});

it('starts no trial for someone new at the limit, and leaves the lead as it was', function () {
    ($this->join)();
    $trial = Plan::factory()->for($this->gym)->create(['price' => Money::zero(), 'for_trials' => true]);
    $lead = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, $this->main, $this->owner);
    ($this->allow)(members: 1);

    expect(fn () => $lead->startTrial($this->owner, $this->main, $trial))->toThrow(NotInPackage::class)
        ->and($lead->refresh()->member_id)->toBeNull()
        ->and(Member::query()->count())->toBe(1);
});

it('refuses a file with more running memberships than there is room for, saying how many fit', function () {
    ($this->join)();
    ($this->allow)(members: 3);
    $check = fn (string ...$lines): MemberImport => MemberImport::check($this->owner, 'members.csv', "full_name,phone,gender,date_of_birth,home_branch,plan,starts_on,ends_on,amount_paid\n".implode("\n", $lines)."\n", $this->gym->today());
    $running = fn (int $number): string => "Member {$number},09110000{$number},,,Main Branch,Monthly,2026-11-20,,";

    expect(fn () => $check($running(11), $running(12), $running(13)))
        ->toThrow(FileRefused::class, 'The file has 3 members with a running membership. The gym\'s platform plan allows 3 members with a running membership. There is room for 2 more.')
        ->and(MemberImport::query()->exists())->toBeFalse();

    // People whose membership ended don't count.
    $import = $check($running(11), $running(12), 'Member 14,0911000014,,,Main Branch,Monthly,2026-09-01,,');
    // Someone joins at the desk before it is imported.
    ($this->join)();
    app(MemberImporter::class)->importNext($import);

    expect($import->rows()->orderBy('line_number')->pluck('outcome')->all())->toBe([MemberImportRowOutcome::Added, MemberImportRowOutcome::Failed, MemberImportRowOutcome::Added])
        ->and(fn () => $check('Member 15,0911000015,,,Main Branch,,,,'))->toThrow(FileRefused::class, 'Nobody in the file has a running membership.');
});

it('adds no branch and adds or restores no staff at the limit', function () {
    $left = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $left->delete();
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ($this->allow)(branches: 1, staff: Staff::query()->count());

    Livewire::test(ListBranches::class)->assertSee('platform plan allows 1 branch.')->assertActionDisabled('create');
    Livewire::test(ListStaff::class)->assertSee('No more can be added.')->assertActionDisabled('create');
    Livewire::test(Dashboard::class)->assertOk();

    actingAsStaff($this->gym, StaffRole::Owner);
    $this->postJson("{$this->url}/branches", ['name' => 'Bole', 'code' => 'BOLE'])->assertForbidden()->assertJsonPath('code', 'PACKAGE_LIMIT');
    $this->postJson("{$this->url}/staff", ['name' => 'Hana Girma', 'phone' => '0922112244', 'role' => 'receptionist', 'works_at_all_branches' => true])->assertForbidden()->assertJsonPath('code', 'PACKAGE_LIMIT');
    $this->postJson("{$this->url}/staff/{$left->id}/restore")->assertForbidden()->assertJsonPath('code', 'PACKAGE_LIMIT');
    expect($left->refresh()->trashed())->toBeTrue();
});

it('shows the platform which gyms are at or over a limit', function () {
    ($this->join)();
    ($this->join)();
    ($this->allow)(members: 1, branches: 1, staff: 50);
    $roomy = Organization::factory()->create(['name' => 'Bole Fitness']);
    app(CurrentOrganization::class)->run($roomy, fn (): GymSubscription => GymSubscription::start($roomy, new SubscriptionTerms(PlatformPlan::factory()->including([], [Limit::Members->value => 5])->create())));
    $unbilled = Organization::factory()->create(['name' => 'Piassa Gym']);
    actingAsPlatformAdminInPanel();

    Livewire::test(ListGyms::class)
        ->assertCanSeeTableRecords([$this->gym, $roomy, $unbilled])
        ->assertTableColumnStateSet('at_a_limit', ['Members 2 of 1', 'Branches 1 of 1'], $this->gym)
        ->assertTableColumnStateSet('at_a_limit', null, $roomy)
        ->filterTable('at_a_limit')
        ->assertCanSeeTableRecords([$this->gym])
        ->assertCanNotSeeTableRecords([$roomy, $unbilled]);
});
