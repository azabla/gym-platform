<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Filament\Staff\Pages\Reports;
use App\Filament\Staff\Resources\Leads\LeadResource;
use App\Filament\Staff\Resources\Leads\Pages\ListLeads;
use App\Filament\Staff\Resources\Leads\Pages\ViewLead;
use App\Filament\Staff\Resources\Plans\Pages\EditPlan;
use App\Filament\Staff\Widgets\GymOverview;
use App\Filament\Staff\Widgets\LeadsToFollowUp;
use App\Notifications\LeadText;
use App\Reports\LeadsReport;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->today = $this->gym->today();
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->receptionist = actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
});

it('adds a lead from the list, and adds to it when the phone asks again', function () {
    Livewire::test(ListLeads::class)
        ->callAction('addLead', ['full_name' => 'Dawit Alemu', 'phone' => '0922 11 22 33', 'source' => 'phone_call', 'branch_id' => $this->main->id, 'interest' => 'Mornings', 'next_follow_up_on' => '2026-12-26'])
        ->assertHasNoActionErrors()
        ->assertNotified('Lead added.');

    $lead = Lead::query()->sole();
    expect($lead->source)->toBe(LeadSource::PhoneCall)
        ->and($lead->next_follow_up_on?->toDateString())->toBe('2026-12-26')
        ->and($lead->added_by_staff_id)->toBe($this->receptionist->id);

    Livewire::test(ListLeads::class)
        ->callAction('addLead', ['full_name' => 'Dawit', 'phone' => '0922112233', 'source' => 'desk', 'branch_id' => $this->main->id])
        ->assertHasNoActionErrors()
        ->assertNotified('Dawit Alemu already had a lead with this phone. It was added to their history.');

    expect(Lead::query()->count())->toBe(1);
});

it('logs a call, texts the lead, starts their trial and shows it all on their page', function () {
    $trial = Plan::factory()->for($this->gym)->forTrials()->create();
    $lead = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, $this->main, $this->receptionist);
    $page = fn () => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()]);

    $page()->callAction('logNote', ['kind' => 'call', 'body' => 'Will decide after payday.', 'next_follow_up_on' => '2026-12-28'])->assertHasNoActionErrors()->assertNotified('Logged.');
    $page()->callAction('text', ['text' => 'Your free day is ready.'])->assertHasNoActionErrors();
    $page()->callAction('startTrial', ['branch_id' => $this->main->id, 'plan_id' => $trial->id])->assertHasNoActionErrors();

    Notification::assertSentTo($lead, LeadText::class, fn (LeadText $text): bool => $text->toSms($lead) === 'Demo Gym: Your free day is ready.');

    expect($lead->refresh()->status)->toBe(LeadStatus::Trial)
        ->and($lead->next_follow_up_on?->toDateString())->toBe('2026-12-28')
        ->and($lead->notes()->orderBy('id')->pluck('kind')->all())->toBe([LeadNoteKind::Call, LeadNoteKind::Sms, LeadNoteKind::Trial]);

    $page()->assertSee(['Dawit Alemu', 'On trial', 'Will decide after payday.', 'Trial day at Main.'])
        ->assertActionHidden('startTrial')
        ->assertActionHidden('register')
        ->assertActionHidden('eraseLead');
});

it('registers, follows up, changes, loses and reopens a lead, and lets only owners erase one', function () {
    $lead = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, null, $this->receptionist);
    $page = fn () => Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()]);

    $page()->callAction('followUp', ['assigned_staff_id' => $this->receptionist->id, 'next_follow_up_on' => '2026-12-24'])->assertHasNoActionErrors();
    $page()->callAction('changeLead', ['full_name' => 'Dawit Alemu Bekele', 'source' => 'referral', 'branch_id' => $this->main->id])->assertHasNoActionErrors();
    $page()->callAction('register', ['branch_id' => $this->main->id])->assertHasNoActionErrors();

    expect($lead->refresh()->full_name)->toBe('Dawit Alemu Bekele')
        ->and($lead->assigned_staff_id)->toBe($this->receptionist->id)
        ->and($lead->member_id)->toBe(Member::query()->sole()->id)
        ->and($lead->status)->toBe(LeadStatus::New)
        ->and(LeadResource::getNavigationBadge())->toBe('1');

    $page()->callAction('lose', ['reason' => 'Too far'])->assertHasNoActionErrors();
    expect($lead->refresh()->status)->toBe(LeadStatus::Lost);
    $page()->callAction('reopen')->assertHasNoActionErrors();
    expect($lead->refresh()->isOpen())->toBeTrue();

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $page()->callAction('eraseLead')->assertNotified('Lead erased.');
    expect(Lead::query()->exists())->toBeFalse()
        ->and(Member::query()->exists())->toBeTrue();
});

it('lists only the leads at their branches or with none, and filters them', function () {
    $due = Lead::factory()->for($this->gym)->create(['branch_id' => $this->main->id, 'next_follow_up_on' => $this->today->subDay()->toDateString()]);
    $later = Lead::factory()->for($this->gym)->create(['next_follow_up_on' => $this->today->addDay()->toDateString(), 'source' => LeadSource::Referral]);
    $elsewhere = Lead::factory()->for($this->gym)->create(['branch_id' => $this->bole->id]);

    Livewire::test(ListLeads::class)
        ->assertCanSeeTableRecords([$due, $later])
        ->assertCanNotSeeTableRecords([$elsewhere])
        ->filterTable('due', true)
        ->assertCanSeeTableRecords([$due])
        ->assertCanNotSeeTableRecords([$later])
        ->resetTableFilters()
        ->filterTable('source', 'referral')
        ->assertCanSeeTableRecords([$later])
        ->assertCanNotSeeTableRecords([$due])
        ->resetTableFilters()
        ->searchTable(substr($due->phone, 4))
        ->assertCanSeeTableRecords([$due])
        ->assertCanNotSeeTableRecords([$later]);

    Livewire::test(LeadsToFollowUp::class)->assertCanSeeTableRecords([$due])->assertCanNotSeeTableRecords([$later, $elsewhere]);
});

it('keeps leads from trainers and accountants', function (StaffRole $role) {
    Lead::factory()->for($this->gym)->create();
    actingAsStaffInPanel($this->gym, $role);

    expect(LeadResource::canViewAny())->toBeFalse()
        ->and(LeadsToFollowUp::canView())->toBeFalse();
})->with([[StaffRole::Trainer], [StaffRole::Accountant]]);

it('shows the period\'s leads, trials and joined on the dashboard and in the CSV', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->travelTo(CarbonImmutable::parse('2026-12-21 10:00', 'Africa/Addis_Ababa'));
    $joining = Lead::add('Dawit Alemu', PhoneNumber::of('0922112233'), LeadSource::Desk, $this->main, $owner);
    Lead::add('Selam Bekele', PhoneNumber::of('0922112244'), LeadSource::Referral, $this->bole, $owner);
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    Membership::sell($joining->register($owner, $this->main), Plan::factory()->for($this->gym)->create(['price' => Money::of('2,500')]), $this->today, $owner);

    Livewire::test(GymOverview::class, ['pageFilters' => ['from' => '2026-12-20', 'to' => '2026-12-24']])
        ->assertSee(['New leads', '0 trials, 1 joined; 50% of the new ones joined']);

    $rows = iterator_to_array((new LeadsReport(new ReportPeriod($this->gym, $this->today->subDays(7), $this->today, [$this->main->id])))->rows(), false);
    expect($rows)->toHaveCount(1)
        ->and($rows[0][0])->toBe('Dawit Alemu')
        ->and($rows[0][6])->toBe('Joined')
        ->and($rows[0][7])->toBe('2026-12-21')
        ->and($rows[0][13])->toBe('3');

    Livewire::test(Reports::class)->assertSee('Everyone who asked about joining');
});

it('lets owners mark a plan for free trials only while it is free', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('200')]);

    Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['for_trials' => true])
        ->call('save')
        ->assertHasFormErrors(['for_trials'])
        ->fillForm(['price' => '0'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($plan->refresh()->for_trials)->toBeTrue();
});
