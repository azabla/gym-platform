<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Filament\Staff\Pages\GymSettings;
use App\Filament\Staff\Pages\Inbox;
use App\Filament\Staff\Resources\Leads\LeadResource;
use App\Http\Controllers\JoinController;
use App\Notifications\MessageText;
use App\Notifications\NewLead;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym']);
    [$this->main, $this->bole] = app(CurrentOrganization::class)->run($this->gym, fn (): array => [
        Branch::factory()->for($this->gym)->create(['name' => 'Main']),
        Branch::factory()->for($this->gym)->create(['name' => 'Bole']),
    ]);
});

/**
 * Sign up on the gym's page, with these answers changed.
 *
 * @param  array<string, mixed>  $answers
 */
function signUpOnline(Organization $gym, array $answers = []): TestResponse
{
    return test()->post(route('join.store', $gym->slug), [
        'full_name' => 'Hana Bekele',
        'phone' => '0922 11 22 33',
        'interest' => 'Mornings',
        'agree' => '1',
        ...$answers,
    ]);
}

/** @return list<Lead> */
function leadsOf(Organization $gym): array
{
    return Lead::query()->acrossOrganizations()->where('organization_id', $gym->id)->orderBy('id')->get()->all();
}

it('makes a lead of a sign-up, due today, and tells the desk at that branch without the name', function () {
    [$owner, $receptionist, $elsewhere, $trainer] = app(CurrentOrganization::class)->run($this->gym, function (): array {
        $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
        $receptionist = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist, 'works_at_all_branches' => false]);
        $receptionist->assignToBranches($this->bole);
        $elsewhere = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist, 'works_at_all_branches' => false]);
        $elsewhere->assignToBranches($this->main);

        return [$owner, $receptionist, $elsewhere, Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer])];
    });

    $this->get(route('join', 'demo-gym'))->assertOk()->assertSee('Join Demo Gym')->assertSee('Bole');
    signUpOnline($this->gym, ['branch_id' => $this->bole->id])->assertRedirect(route('join', ['gym' => 'demo-gym', 'lang' => 'en']));
    $this->get(route('join', 'demo-gym'))->assertSee('Thank you!');

    [$lead] = leadsOf($this->gym);
    expect($lead->phone)->toBe('+251922112233')
        ->and($lead->source)->toBe(LeadSource::OnlineForm)
        ->and($lead->branch_id)->toBe($this->bole->id)
        ->and($lead->next_follow_up_on?->toDateString())->toBe($this->gym->today()->toDateString());

    Notification::assertSentTo([$owner, $receptionist], NewLead::class, function (NewLead $message, array $channels, Staff $staff) use ($lead): bool {
        $kept = $message->toArray($staff);

        return $kept['data'] === ['lead_id' => (string) $lead->id]
            && MessageText::forStaff('staff_new_lead', 'body', $kept['details'], 'en') === 'Someone signed up online for Bole. Open the lead to call them.';
    });
    Notification::assertNotSentTo([$elsewhere, $trainer], NewLead::class);
});

it('adds a second sign-up to the same lead, and reopens a lost one to follow up today', function () {
    signUpOnline($this->gym);
    $lead = leadsOf($this->gym)[0];
    $lead->forceFill(['status' => LeadStatus::Lost, 'lost_at' => now(), 'lost_reason' => 'Too far', 'next_follow_up_on' => null])->save();

    signUpOnline($this->gym, ['full_name' => 'Somebody Else', 'phone' => '+251922112233']);

    $leads = leadsOf($this->gym);
    expect($leads)->toHaveCount(1)
        ->and($leads[0]->full_name)->toBe('Hana Bekele')
        ->and($leads[0]->isOpen())->toBeTrue()
        ->and($leads[0]->next_follow_up_on?->toDateString())->toBe($this->gym->today()->toDateString());

    $signUps = app(CurrentOrganization::class)->run($this->gym, fn (): int => $leads[0]->notes()->where('kind', LeadNoteKind::SignedUp->value)->count());
    expect($signUps)->toBe(2);
});

it('answers a member the same as anyone, without a lead', function () {
    app(CurrentOrganization::class)->run($this->gym, function (): void {
        $member = Member::factory()->for($this->gym)->for($this->main, 'homeBranch')->create(['phone' => '+251922112233']);
        Membership::factory()->for($member)->create();
    });

    signUpOnline($this->gym)->assertSessionHas('signed_up', true)->assertSessionHasNoErrors();

    expect(leadsOf($this->gym))->toBe([]);
    Notification::assertNothingSent();
});

it('refuses answers that are missing or wrong, in the page\'s language', function () {
    $otherGyms = Branch::factory()->for(Organization::factory())->create();

    signUpOnline($this->gym, ['full_name' => '', 'phone' => '123', 'branch_id' => $otherGyms->id, 'agree' => null, 'lang' => 'am'])
        ->assertRedirect(route('join', ['gym' => 'demo-gym', 'lang' => 'am']))
        ->assertSessionHasErrors([
            'full_name' => __('join.errors.full_name', locale: 'am'),
            'phone' => __('join.errors.phone', locale: 'am'),
            'branch_id' => __('join.errors.branch', locale: 'am'),
            'agree' => __('join.errors.agree', locale: 'am'),
        ]);

    expect(leadsOf($this->gym))->toBe([]);
});

it('comes in the gym\'s language, or the one picked', function () {
    $this->gym->update(['message_language' => 'am']);

    $this->get(route('join', 'demo-gym'))->assertSee('ስምዎ')->assertDontSee('Your name');
    $this->get(route('join', ['gym' => 'demo-gym', 'lang' => 'en']))->assertSee('Your name');
});

it('takes five sign-ups an hour from one address, and drops programs that fill in the hidden field', function () {
    signUpOnline($this->gym, ['website' => 'https://spam.example'])->assertSessionHas('signed_up', true);
    expect(leadsOf($this->gym))->toBe([]);

    foreach (range(1, JoinController::SIGN_UPS_AN_HOUR) as $number) {
        signUpOnline($this->gym, ['phone' => "092211220{$number}"])->assertSessionHasNoErrors();
    }

    signUpOnline($this->gym, ['phone' => '0922112209'])->assertSessionHasErrors('form');
    expect(leadsOf($this->gym))->toHaveCount(JoinController::SIGN_UPS_AN_HOUR);

    $this->travel(61)->minutes();
    signUpOnline($this->gym, ['phone' => '0922112209'])->assertSessionHasNoErrors();
});

it('is closed for a paused gym, and missing for an unknown one', function () {
    $this->gym->forceFill(['suspended_at' => now()])->save();

    $this->get(route('join', 'demo-gym'))->assertForbidden()->assertSee('Sign-up is closed');
    signUpOnline($this->gym)->assertForbidden();
    expect(leadsOf($this->gym))->toBe([]);

    $this->get(route('join', 'nowhere'))->assertNotFound();
});

it('gives staff the link in Gym settings, and opens the lead from the inbox, or the list once erased', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(GymSettings::class)->assertSee(route('join', 'demo-gym'));

    $lead = Lead::factory()->for($this->gym)->create();
    $message = $owner->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'staff_new_lead',
        'data' => NewLead::for($lead)->toArray($owner),
    ]);

    Livewire::test(Inbox::class)->callTableAction('open', $message)->assertRedirect(LeadResource::getUrl('view', ['record' => $lead]));

    $lead->delete();
    Livewire::test(Inbox::class)->callTableAction('open', $message)->assertRedirect(LeadResource::getUrl());
});
