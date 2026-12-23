<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->staffRoute = fn (string $name, array $parameters = []): string => route("api.v1.organizations.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('adds a lead, follows them up, gives a trial once and shows the history', function () {
    $staff = actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $trial = Plan::factory()->for($this->gym)->forTrials()->create();

    $id = $this->postJson(($this->staffRoute)('leads.store'), ['full_name' => 'Dawit Alemu', 'phone' => '0922 11 22 33', 'source' => 'phone_call', 'branch_id' => $this->main->id])
        ->assertCreated()
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.phone', '+251922112233')
        ->json('data.id');

    // The same phone again adds to the lead.
    $this->postJson(($this->staffRoute)('leads.store'), ['full_name' => 'Dawit', 'phone' => '+251922112233', 'source' => 'desk'])
        ->assertOk()
        ->assertJsonPath('data.id', $id)
        ->assertJsonCount(1, 'data.history');

    $this->postJson(($this->staffRoute)('leads.notes.store', ['lead' => $id]), ['kind' => 'call', 'body' => 'Will decide today', 'next_follow_up_on' => '2026-12-24'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'contacted')
        ->assertJsonPath('data.history.0.body', 'Will decide today')
        ->assertJsonPath('data.history.0.by.id', $staff->id);

    $this->getJson(($this->staffRoute)('leads.index', ['due' => 1]))->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.history');
    $this->getJson(($this->staffRoute)('leads.index', ['search' => '0922112233']))->assertJsonCount(1, 'data');
    $this->getJson(($this->staffRoute)('leads.index', ['search' => 'nobody']))->assertJsonCount(0, 'data');

    $this->patchJson(($this->staffRoute)('leads.update', ['lead' => $id]), ['interest' => 'Mornings', 'assigned_staff_id' => $staff->id, 'next_follow_up_on' => null])
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Dawit Alemu')
        ->assertJsonPath('data.interest', 'Mornings')
        ->assertJsonPath('data.assigned_to.id', $staff->id)
        ->assertJsonPath('data.next_follow_up_on', null);

    $memberId = $this->postJson(($this->staffRoute)('leads.trial.store', ['lead' => $id]), ['branch_id' => $this->main->id, 'plan_id' => $trial->id])
        ->assertCreated()
        ->assertJsonPath('data.status', 'trial')
        ->json('data.member_id');
    expect(Member::query()->findOrFail($memberId)->full_name)->toBe('Dawit Alemu');

    $this->postJson(($this->staffRoute)('leads.trial.store', ['lead' => $id]), ['branch_id' => $this->main->id, 'plan_id' => $trial->id])->assertUnprocessable();

    $this->getJson(($this->staffRoute)('dashboard'))->assertJsonPath('data.leads', ['new' => 1, 'trials' => 1, 'joined' => 0, 'share_joined' => 0]);
});

it('loses and reopens a lead, and answers what the rules refuse on the field', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $lead = Lead::factory()->for($this->gym)->create();

    $this->postJson(($this->staffRoute)('leads.reopen', ['lead' => $lead->id]))->assertUnprocessable()->assertJsonValidationErrors('lead');
    $this->patchJson(($this->staffRoute)('leads.update', ['lead' => $lead->id]), ['full_name' => 'Changed', 'next_follow_up_on' => '2026-12-23'])->assertUnprocessable()->assertJsonValidationErrors('next_follow_up_on');
    expect($lead->refresh()->full_name)->not->toBe('Changed');

    $this->postJson(($this->staffRoute)('leads.lost', ['lead' => $lead->id]), ['reason' => 'Too far'])->assertOk()->assertJsonPath('data.lost.reason', 'Too far');
    $this->postJson(($this->staffRoute)('leads.notes.store', ['lead' => $lead->id]), ['kind' => 'call', 'body' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors('lead');
    $this->postJson(($this->staffRoute)('leads.reopen', ['lead' => $lead->id]))->assertOk()->assertJsonPath('data.status', 'new')->assertJsonPath('data.lost', null);

    // The online form's own source, a branch they don't work at, and another gym's staff.
    $this->postJson(($this->staffRoute)('leads.store'), ['full_name' => 'Sara', 'phone' => '0922112244', 'source' => 'online_form', 'branch_id' => $this->bole->id, 'assigned_staff_id' => 999999])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['source', 'branch_id', 'assigned_staff_id']);
});

it('keeps leads to those who work with them, at their branches', function () {
    $elsewhere = Lead::factory()->for($this->gym)->create(['branch_id' => $this->bole->id, 'phone' => '+251922112255']);
    $anywhere = Lead::factory()->for($this->gym)->create();

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->getJson(($this->staffRoute)('leads.index'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $anywhere->id);
    $this->getJson(($this->staffRoute)('leads.show', ['lead' => $elsewhere->id]))->assertForbidden();
    $this->getJson(($this->staffRoute)('reports.leads'))->assertForbidden();
    // Someone at the other branch asks here: it is added there, and its history stays there.
    $this->postJson(($this->staffRoute)('leads.store'), ['full_name' => 'Sara', 'phone' => '0922112255', 'source' => 'desk'])->assertOk()->assertJsonPath('data.id', $elsewhere->id)->assertJsonMissingPath('data.history');

    foreach ([StaffRole::Trainer, StaffRole::Accountant] as $role) {
        actingAsStaff($this->gym, $role);
        $this->getJson(($this->staffRoute)('leads.index'))->assertForbidden();
        $this->getJson(($this->staffRoute)('dashboard'))->assertOk()->assertJsonMissingPath('data.leads');
    }

    actingAsStaff($this->gym, StaffRole::Owner);
    $this->get(($this->staffRoute)('reports.leads'))->assertOk()->assertDownload();
});

it('makes a plan for trials through the API only when it is free', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $plan = ['name' => 'Trial day', 'price' => '100', 'duration_count' => 1, 'duration_unit' => 'day', 'for_trials' => true];

    $this->postJson(($this->staffRoute)('plans.store'), $plan)->assertUnprocessable()->assertJsonValidationErrors('for_trials');
    $id = $this->postJson(($this->staffRoute)('plans.store'), [...$plan, 'price' => '0'])->assertCreated()->assertJsonPath('data.for_trials', true)->json('data.id');
    $this->patchJson(($this->staffRoute)('plans.update', ['plan' => $id]), ['price' => '50'])->assertUnprocessable()->assertJsonValidationErrors('price');

    $paid = Plan::factory()->for($this->gym)->create(['price' => Money::of('500')]);
    $this->patchJson(($this->staffRoute)('plans.update', ['plan' => $paid->id]), ['for_trials' => true])->assertUnprocessable()->assertJsonValidationErrors('for_trials');
});
