<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Exceptions\LeadRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->today = $this->gym->today();
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist, 'works_at_all_branches' => false]);
    $this->receptionist->assignToBranches($this->main);
    $this->phone = PhoneNumber::of('0922 11 22 33');
});

/**
 * The staff member, current, and whether they may do the ability.
 */
function mayOnLead(Staff $staff, string $ability, mixed $arguments): bool
{
    app(CurrentStaff::class)->set($staff);

    return Gate::forUser($staff->user)->allows($ability, $arguments);
}

it('adds a lead, logs a call with the next follow-up and finds them due on the day', function () {
    $lead = Lead::add('Dawit Alemu', $this->phone, LeadSource::PhoneCall, $this->main, $this->receptionist, interest: 'Monthly, mornings');

    expect($lead->status)->toBe(LeadStatus::New)
        ->and($lead->phone)->toBe('+251922112233')
        ->and($lead->added_by_staff_id)->toBe($this->receptionist->id)
        ->and(Lead::query()->dueBy($this->today)->exists())->toBeFalse();

    $lead->logNote(LeadNoteKind::Call, 'Wants to start after the holidays.', $this->receptionist, $this->today->addDays(3));

    expect($lead->refresh()->status)->toBe(LeadStatus::Contacted)
        ->and($lead->next_follow_up_on?->toDateString())->toBe('2026-12-27')
        ->and($lead->notes()->sole()->kind)->toBe(LeadNoteKind::Call)
        ->and(Lead::query()->dueBy($this->today->addDays(3))->pluck('id')->all())->toBe([$lead->id]);
});

it('adds to the open lead when the phone asks again, and reopens a lost one', function () {
    $lead = Lead::add('Dawit Alemu', $this->phone, LeadSource::PhoneCall, null, $this->receptionist);
    $again = Lead::add('Dawit A.', $this->phone, LeadSource::OnlineForm, $this->main, null, interest: 'Classes');

    expect($again->id)->toBe($lead->id)
        ->and(Lead::query()->count())->toBe(1)
        ->and($again->branch_id)->toBe($this->main->id)
        ->and($again->notes()->sole()->kind)->toBe(LeadNoteKind::SignedUp);

    $lead->refresh()->lose('Joined another gym.', $this->receptionist);
    $back = Lead::add('Dawit Alemu', $this->phone, LeadSource::Desk, $this->main, $this->receptionist);

    expect($back->id)->toBe($lead->id)
        ->and($back->status)->toBe(LeadStatus::New)
        ->and($back->lost_at)->toBeNull()
        ->and($back->notes()->pluck('kind')->all())->toContain(LeadNoteKind::Reopened);
});

it('follows a new online sign-up up today', function () {
    $lead = Lead::add('Selam Bekele', $this->phone, LeadSource::OnlineForm, $this->main, null, interest: 'Yoga');

    expect($lead->next_follow_up_on?->toDateString())->toBe('2026-12-24')
        ->and($lead->notes()->sole()->body)->toBe('Yoga');
});

it('loses a lead with the reason and reopens it as it was', function () {
    $lead = Lead::add('Dawit Alemu', $this->phone, LeadSource::PhoneCall, null, $this->receptionist, followUpOn: $this->today);
    $lead->logNote(LeadNoteKind::Visit, 'Looked around.', $this->receptionist);
    $lead->lose('Too far from home.', $this->receptionist);

    expect($lead->refresh()->status)->toBe(LeadStatus::Lost)
        ->and($lead->lost_reason)->toBe('Too far from home.')
        ->and($lead->next_follow_up_on)->toBeNull();

    $lead->reopen($this->receptionist);

    expect($lead->refresh()->status)->toBe(LeadStatus::Contacted);
});

it('refuses what the lead rules refuse', function (Closure $act, string $field) {
    expect(fn () => $act->call($this))->toThrow(function (LeadRefused $refusal) use ($field) {
        expect($refusal->field)->toBe($field);
    });
})->with([
    'a member with a membership now' => [function () {
        $member = Member::factory()->for($this->main, 'homeBranch')->create(['phone' => $this->phone->e164]);
        Membership::sell($member, Plan::factory()->for($this->gym)->create(), $this->today->subDays(3), $this->receptionist);
        Lead::add('Hana', $this->phone, LeadSource::Desk, $this->main, $this->receptionist);
    }, 'phone'],
    'a follow-up day passed' => [fn () => Lead::add('Hana', $this->phone, LeadSource::Desk, $this->main, $this->receptionist, followUpOn: $this->today->subDay()), 'next_follow_up_on'],
    'a branch they don\'t work at' => [fn () => Lead::add('Hana', $this->phone, LeadSource::Desk, $this->bole, $this->receptionist), 'branch_id'],
    'given to a trainer' => [fn () => Lead::add('Hana', $this->phone, LeadSource::Desk, $this->main, $this->receptionist, assignedTo: Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer])), 'assigned_staff_id'],
    'a note on a lost lead' => [function () {
        $lead = Lead::add('Hana', $this->phone, LeadSource::Desk, $this->main, $this->receptionist);
        $lead->lose('No.', $this->receptionist);
        $lead->logNote(LeadNoteKind::Call, 'Called.', $this->receptionist);
    }, 'lead'],
    'reopening an open lead' => [fn () => Lead::add('Hana', $this->phone, LeadSource::Desk, $this->main, $this->receptionist)->reopen($this->receptionist), 'lead'],
    'reopening while another is open' => [function () {
        $lost = Lead::factory()->for($this->gym)->create(['phone' => $this->phone->e164, 'status' => LeadStatus::Lost, 'lost_at' => now()]);
        Lead::factory()->for($this->gym)->create(['phone' => $this->phone->e164]);
        $lost->reopen($this->receptionist);
    }, 'phone'],
]);

it('lets owners work with every lead, managers and receptionists with their branches\', and nobody else', function () {
    $atMain = Lead::factory()->for($this->gym)->create(['branch_id' => $this->main->id]);
    $atBole = Lead::factory()->for($this->gym)->create(['branch_id' => $this->bole->id]);
    $anywhere = Lead::factory()->for($this->gym)->create();
    $owner = Staff::factory()->for($this->gym)->owner()->create();

    expect(mayOnLead($owner, 'update', $atBole))->toBeTrue()
        ->and(mayOnLead($owner, 'delete', $atBole))->toBeTrue()
        ->and(mayOnLead($this->receptionist, 'update', $atMain))->toBeTrue()
        ->and(mayOnLead($this->receptionist, 'update', $anywhere))->toBeTrue()
        ->and(mayOnLead($this->receptionist, 'view', $atBole))->toBeFalse()
        ->and(mayOnLead($this->receptionist, 'delete', $atMain))->toBeFalse()
        ->and(Lead::query()->seenBy($this->receptionist)->pluck('id')->sort()->values()->all())->toBe([$atMain->id, $anywhere->id]);

    foreach ([StaffRole::Trainer, StaffRole::Accountant] as $role) {
        expect(mayOnLead(Staff::factory()->for($this->gym)->create(['role' => $role]), 'viewAny', Lead::class))->toBeFalse();
    }
});

it('erases leads that never joined a year after anything last happened, keeping joined ones', function () {
    $member = Member::factory()->for($this->main, 'homeBranch')->create();
    $stale = Lead::factory()->for($this->gym)->create(['last_activity_at' => now()->subMonths(12)->subDay()]);
    $staleLost = Lead::factory()->for($this->gym)->create(['status' => LeadStatus::Lost, 'lost_at' => now()->subYears(2), 'last_activity_at' => now()->subYears(2)]);
    $recent = Lead::factory()->for($this->gym)->create(['last_activity_at' => now()->subMonths(11)]);
    $joined = Lead::factory()->for($this->gym)->create(['status' => LeadStatus::Joined, 'member_id' => $member->id, 'joined_at' => now()->subYears(2), 'last_activity_at' => now()->subYears(2)]);
    $stale->note(LeadNoteKind::Note, 'Old note', null);
    $stale->forceFill(['last_activity_at' => now()->subMonths(13)])->save();

    $this->artisan('leads:erase-stale')->expectsOutput('Erased 2 leads.')->assertSuccessful();

    expect(Lead::query()->pluck('id')->sort()->values()->all())->toBe([$recent->id, $joined->id])
        ->and($staleLost->exists && Lead::query()->whereKey($staleLost->id)->exists())->toBeFalse();
});
