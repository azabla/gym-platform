<?php

declare(strict_types=1);

use App\Audiences\AudienceMembers;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Pages\Reports;
use App\Filament\Staff\Resources\Leads\Pages\ListLeads;
use App\Filament\Staff\Resources\Leads\Pages\ViewLead;
use App\Filament\Staff\Resources\Members\Pages\CreateMember;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Reports\LeadsReport;
use App\Reports\ReferralsReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->today = $this->gym->today();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->monthly = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'price' => Money::of('2,500')]);
    $this->owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->friendOf = fn (Member $referrer, Branch $branch): Member => tap(
        Member::factory()->for($branch, 'homeBranch')->create(),
        fn (Member $friend) => Referrals::recordFor($friend, $referrer),
    );
});

it('lets owners set what each side gets, kept in the money log, and turn it off', function () {
    Livewire::test(GymSettings::class)
        ->callAction(TestAction::make('changeReferralTerms')->schemaComponent('refer-a-friend'), ['reward' => 'a lot', 'welcome' => '10%'])
        ->assertHasActionErrors(['reward']);

    Livewire::test(GymSettings::class)
        ->callAction(TestAction::make('changeReferralTerms')->schemaComponent('refer-a-friend'), ['reward' => '300', 'welcome' => '10%'])
        ->assertHasNoActionErrors()
        ->assertNotified('Refer a friend is on.');

    Livewire::test(GymSettings::class)->assertSee(['300.00 ETB off', '10% off']);
    expect(ActivityRecord::query()->where('action', ActivityAction::ReferralTermsSet)->count())->toBe(1);

    Livewire::test(GymSettings::class)
        ->callAction(TestAction::make('changeReferralTerms')->schemaComponent('refer-a-friend'), ['reward' => null, 'welcome' => null])
        ->assertNotified('Refer a friend is off.');
    expect(ReferralTerms::of($this->gym)->areOn())->toBeFalse();

    actingAsStaffInPanel($this->gym, StaffRole::Manager);
    Livewire::test(GymSettings::class)->assertActionDoesNotExist(TestAction::make('changeReferralTerms')->schemaComponent('refer-a-friend'));
});

it('registers a member sent by another, and refuses one the member can\'t have sent', function () {
    ReferralTerms::of($this->gym)->set(null, '10%');
    $selam = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Selam Bekele']);
    Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, $this->main, $this->owner, referredBy: $this->hana);
    $form = fn (Member $referrer) => Livewire::test(CreateMember::class)
        ->fillForm(['full_name' => 'Dawit Alemu', 'phone' => '0922112233', 'home_branch_id' => $this->main->id, 'referred_by_member_id' => $referrer->id])
        ->call('create');

    // Hana sent them as a lead first.
    $form($selam)->assertHasFormErrors(['referred_by_member_id' => 'Hana Girma already sent them.']);
    $form($this->hana)->assertHasNoFormErrors();

    $friend = Member::query()->where('phone', '+251922112233')->sole();
    expect($friend->referred_by_member_id)->toBe($this->hana->id)
        ->and(PromoCode::query()->sole()->member_id)->toBe($friend->id);
});

it('finds the member who sent a lead by their code, and shows them on the lead', function () {
    $search = Livewire::test(ListLeads::class)->mountAction('addLead')->instance()
        ->getSchema('mountedActionSchema0')->getFlatFields()['referred_by_member_id'];
    expect($search->getSearchResults(strtolower($this->hana->referral_code)))->toBe([$this->hana->id => "Hana Girma · {$this->hana->phone}"]);

    Livewire::test(ListLeads::class)
        ->callAction('addLead', ['full_name' => 'Dawit Alemu', 'phone' => '0922112233', 'source' => 'referral', 'branch_id' => $this->main->id, 'referred_by_member_id' => $this->hana->id])
        ->assertHasNoActionErrors();

    $lead = Lead::query()->sole();
    expect($lead->referred_by_member_id)->toBe($this->hana->id);
    Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertSee(['Sent by', 'Hana Girma']);

    $row = iterator_to_array((new LeadsReport(new ReportPeriod($this->gym, $this->today, $this->today)))->rows(), false)[0];
    expect($row[16])->toBe('Hana Girma');

    // Nobody sends themselves; the action says so and nothing is added.
    Livewire::test(ListLeads::class)
        ->callAction('addLead', ['full_name' => 'Hana', 'phone' => (string) $this->hana->phone, 'source' => 'referral', 'referred_by_member_id' => $this->hana->id])
        ->assertNotified('Someone can\'t be sent by themselves.');
    expect(Lead::query()->count())->toBe(1);
});

it('records who sent a member from their page until their first plan', function () {
    $friend = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Dawit Alemu']);
    $regular = Member::factory()->for($this->main, 'homeBranch')->create();
    Membership::sell($regular, $this->monthly, $this->today, $this->owner);
    $page = fn (Member $member) => Livewire::test(ViewMember::class, ['record' => $member->getRouteKey()]);

    $page($regular)->assertActionHidden('setReferrer');
    $page($friend)
        ->callAction('setReferrer', ['referred_by_member_id' => $this->hana->id])
        ->assertHasNoActionErrors()
        ->assertNotified('Hana Girma sent Dawit Alemu.');

    expect($friend->refresh()->referred_by_member_id)->toBe($this->hana->id);
    $page($friend)->assertActionHidden('setReferrer')->assertSee('Hana Girma');
});

it('shows a member\'s code, link, friends and rewards on their page', function () {
    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])->assertDontSee('Invite link');

    ReferralTerms::of($this->gym)->set('300', null);
    ($this->friendOf)($this->hana, $this->main);
    Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, null, $this->owner, referredBy: $this->hana);
    $membership = Membership::sell($this->hana->friendsSent()->sole(), $this->monthly, $this->today, $this->owner);
    Payment::receive($membership, Money::of('2,500'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner);

    $code = Referrals::rewardsOf($this->hana)->sole()->code;
    expect(Referrals::countsFor($this->hana))->toBe(['sent' => 2, 'joined' => 1, 'rewarded' => 1]);
    Livewire::test(ViewMember::class, ['record' => $this->hana->getRouteKey()])
        ->assertSee([$this->hana->referral_code, "/join/demo-gym?ref={$this->hana->referral_code}", '2 sent, 1 joined', "{$code}: 300.00 ETB off, until 24 Mar 2027"]);
});

it('finds the members sent by another, in the list and in an audience', function () {
    $friend = ($this->friendOf)($this->hana, $this->main);

    Livewire::test(ListMembers::class)
        ->filterTable('sent_by_a_member', true)
        ->assertCanSeeTableRecords([$friend])
        ->assertCanNotSeeTableRecords([$this->hana]);

    $rules = AudienceRules::fromArray(['sent_by_a_member' => '1']);
    expect($rules->toArray())->toBe(['sent_by_a_member' => true])
        ->and(AudienceMembers::matching($rules, $this->owner)->sole()->id)->toBe($friend->id);
});

it('lists the friends sent in the period at the branches, with their first plan and the reward, as a CSV', function () {
    ReferralTerms::of($this->gym)->set('10%', null);
    $joined = ($this->friendOf)($this->hana, $this->main);
    $waiting = ($this->friendOf)($this->hana, $this->main);
    ($this->friendOf)($this->hana, $this->bole);
    $membership = Membership::sell($joined, $this->monthly, $this->today, $this->owner);
    Payment::receive($membership, Money::of('2,500'), PaymentMethod::Cash, null, $this->main, $this->today, $this->owner);

    $rows = iterator_to_array((new ReferralsReport(new ReportPeriod($this->gym, $this->today, $this->today, [$this->main->id])))->rows(), false);
    expect($rows)->toBe([
        [$joined->full_name, (string) $joined->phone, 'Main', 'Hana Girma', (string) $this->hana->phone, '2026-12-24', 'Monthly', '2026-12-24', Referrals::rewardsOf($this->hana)->sole()->code, '10%', 'No'],
        [$waiting->full_name, (string) $waiting->phone, 'Main', 'Hana Girma', (string) $this->hana->phone, '2026-12-24', '', '', '', '', ''],
    ]);

    Livewire::test(Reports::class)->assertSee('Friends sent by members');
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist);
    Livewire::test(Reports::class)->assertDontSee('Friends sent by members');
});
