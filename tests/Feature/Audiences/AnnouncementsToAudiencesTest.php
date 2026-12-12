<?php

declare(strict_types=1);

use App\Domains\Announcements\Models\Announcement;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Announcements\Pages\CreateAnnouncement;
use App\Notifications\AnnouncementMade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    $this->lapse = function (Branch $branch, string $endsOn) use ($plan): Member {
        $member = Member::factory()->for($branch, 'homeBranch')->create();
        Membership::factory()->for($member)->for($plan)->create(['starts_on' => CarbonImmutable::parse($endsOn)->subMonth()->toDateString(), 'ends_on' => $endsOn]);

        return $member;
    };
    $this->audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));
});

it('sends a scheduled announcement to whoever is in the audience when it goes, at the poster\'s branches', function () {
    $atMain = ($this->lapse)($this->main, '2026-10-31');
    $atBole = ($this->lapse)($this->bole, '2026-10-31');
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager]);
    $manager->assignToBranches($this->main);
    $announcement = Announcement::post($manager, 'We miss you', 'Come back this week.', sendAt: CarbonImmutable::parse('2026-12-19 09:00', 'Africa/Addis_Ababa'), audience: $this->audience);
    $lapsedSince = ($this->lapse)($this->main, '2026-11-10');
    app(CurrentOrganization::class)->clear();

    $this->travelTo(CarbonImmutable::parse('2026-12-19 09:01', 'Africa/Addis_Ababa'));
    $this->artisan('announcements:send-due');

    Notification::assertSentTo([$atMain, $lapsedSince], AnnouncementMade::class);
    Notification::assertNotSentTo($atBole, AnnouncementMade::class);
    expect($announcement->fresh()->recipients_count)->toBe(2)
        ->and($announcement->fresh()->branch_id)->toBeNull();
});

it('posts to an audience in the panel, saying how many it goes to', function () {
    ($this->lapse)($this->main, '2026-10-31');
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(CreateAnnouncement::class)
        ->fillForm(['title' => 'We miss you', 'body' => 'Come back.', 'to_an_audience' => true, 'audience_id' => $this->audience->id, 'send_now' => false, 'send_at' => '2026-12-19 09:00:00'])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('It goes to 1 member.');

    expect(Announcement::query()->sole()->audience_id)->toBe($this->audience->id);
});

it('takes audience_id through the API instead of a branch, and refuses an archived audience', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $url = route('api.v1.organizations.announcements.store', ['organization' => 'demo-gym']);
    $body = ['title' => 'We miss you', 'body' => 'Come back.', 'send_at' => '2026-12-19T09:00:00+03:00'];

    $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors(['branch_id']);
    $this->postJson($url, [...$body, 'audience_id' => $this->audience->id])
        ->assertCreated()
        ->assertJsonPath('data.audience.name', 'To win back')
        ->assertJsonPath('data.branch', null);

    $this->audience->delete();
    $this->postJson($url, [...$body, 'audience_id' => $this->audience->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['audience_id' => 'This audience is archived. Choose another.']);
});
